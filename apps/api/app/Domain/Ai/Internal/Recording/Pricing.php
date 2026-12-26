<?php

namespace App\Domain\Ai\Internal\Recording;

use App\Domain\Ai\Usage;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Cena volání z ceníku v konfiguraci (USD za milion tokenů). Počítá se při zápisu, ne zpětně.
 *
 * @phpstan-type Rates array{input: float|int, output: float|int, cache_read: float|int, cache_write_short: float|int, cache_write_long: float|int}
 * @phpstan-type Price array{input: float|int, output: float|int, cache_read: float|int, cache_write_short: float|int, cache_write_long: float|int, long_prompt?: array{above_tokens: int, prices: Rates}, speech?: bool, previous?: array{until: string, prices: Rates}}
 * @phpstan-type PriceList array<string, Price>
 */
final readonly class Pricing
{
    /**
     * @param  PriceList  $prices
     * @param  string  $estimateModel  model, jehož cenou se odhadne volání mimo ceník
     *
     * @throws InvalidArgumentException když model pro odhad v ceníku není: odhad by byl tichá nula
     */
    public function __construct(private array $prices, private string $estimateModel)
    {
        if (! $this->lists($estimateModel)) {
            throw new InvalidArgumentException("Model pro odhad útraty {$estimateModel} z `ai.unpriced_estimate_model` není v ceníku `ai.prices`.");
        }
    }

    public function lists(string $model): bool
    {
        return isset($this->prices[$model]);
    }

    /**
     * Konzervativní odhad ceny volání mimo ceník.
     */
    public function estimateMicroUsd(Usage $usage): int
    {
        return self::cost($this->prices[$this->estimateModel], $usage);
    }

    /**
     * Cena v miliontinách dolaru, nebo `null`, když model v ceníku není.
     */
    public function microUsd(string $model, Usage $usage, ?DateTimeImmutable $occurredAt = null): ?int
    {
        $price = $this->prices[$model] ?? null;

        if (isset($price['previous']) && ($occurredAt ?? new DateTimeImmutable) < new DateTimeImmutable($price['previous']['until'])) {
            $price = $price['previous']['prices'];
        }

        return $price === null ? null : self::cost($price, $usage);
    }

    public function pricesSpeech(string $model): bool
    {
        return $this->prices[$model]['speech'] ?? false;
    }

    /**
     * Cena všech pokusů volání. Zaokrouhlí se až součet.
     *
     * @param  Price  $price
     */
    private static function cost(array $price, Usage $usage): int
    {
        return (int) round(array_sum(array_map(fn (Usage $attempt): float => self::attemptCost($price, $attempt), $usage->attempts())));
    }

    /**
     * Cena jednoho requestu; o sazbě za dlouhý prompt rozhoduje jen jeho vlastní vstup.
     *
     * @param  Price  $price
     */
    private static function attemptCost(array $price, Usage $usage): float
    {
        $promptTokens = $usage->inputTokens + $usage->cacheReadTokens + $usage->cacheWriteShortTokens + $usage->cacheWriteLongTokens;
        if (isset($price['long_prompt']) && $promptTokens > $price['long_prompt']['above_tokens']) {
            $price = $price['long_prompt']['prices'];
        }

        // Cena za milion tokenů × počet tokenů = cena v miliontinách dolaru.
        return (float) (
            $usage->inputTokens * $price['input']
            + $usage->outputTokens * $price['output']
            + $usage->cacheReadTokens * $price['cache_read']
            + $usage->cacheWriteShortTokens * $price['cache_write_short']
            + $usage->cacheWriteLongTokens * $price['cache_write_long']
        );
    }
}
