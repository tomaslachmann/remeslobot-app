<?php

namespace App\Domain\Ai\Internal\Recording;

use App\Domain\Ai\Usage;

/**
 * Cena volání z ceníku v konfiguraci (USD za milion tokenů). Počítá se při zápisu, ne zpětně.
 *
 * @phpstan-type Rates array{input: float|int, output: float|int, cache_read: float|int, cache_write_5m: float|int, cache_write_1h: float|int}
 * @phpstan-type Price array{input: float|int, output: float|int, cache_read: float|int, cache_write_5m: float|int, cache_write_1h: float|int, long_prompt?: array{above_tokens: int, prices: Rates}}
 * @phpstan-type PriceList array<string, Price>
 */
final readonly class Pricing
{
    /**
     * @param  PriceList  $prices
     */
    public function __construct(private array $prices) {}

    /**
     * Cena v miliontinách dolaru, nebo `null`, když model v ceníku není.
     */
    public function microUsd(string $model, Usage $usage): ?int
    {
        $price = $this->prices[$model] ?? null;

        if ($price === null) {
            return null;
        }

        $promptTokens = $usage->inputTokens + $usage->cacheReadTokens + $usage->cacheWrite5mTokens + $usage->cacheWrite1hTokens;
        if (isset($price['long_prompt']) && $promptTokens > $price['long_prompt']['above_tokens']) {
            $price = $price['long_prompt']['prices'];
        }

        // Cena za milion tokenů × počet tokenů = cena v miliontinách dolaru.
        return (int) round(
            $usage->inputTokens * $price['input']
            + $usage->outputTokens * $price['output']
            + $usage->cacheReadTokens * $price['cache_read']
            + $usage->cacheWrite5mTokens * $price['cache_write_5m']
            + $usage->cacheWrite1hTokens * $price['cache_write_1h']
        );
    }
}
