<?php

namespace App\Domain\Ai\Internal\Recording;

use App\Domain\Ai\Usage;

/**
 * Cena volání z ceníku v konfiguraci (USD za milion tokenů). Počítá se při zápisu, ne zpětně.
 */
final readonly class Pricing
{
    /**
     * @param  array<string, array{input: float|int, output: float|int, cache_read: float|int, cache_write_5m: float|int, cache_write_1h: float|int, over_100k?: array{input: float|int, output: float|int, cache_read: float|int, cache_write_5m: float|int, cache_write_1h: float|int}}>  $prices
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
        if ($promptTokens > 100_000 && isset($price['over_100k'])) {
            $price = $price['over_100k'];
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
