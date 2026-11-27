<?php

namespace App\Domain\Assistant\ToolMemory;

use InvalidArgumentException;

/**
 * Jak dlouhou paměť nástrojů režim má (CONTEXT: Paměť nástrojů, #1660): z kolika posledních tahů a jak starých
 * se výsledky přehrají a kolik znaků smí mít celý blok a jeden výsledek. Co se nevejde, nahradí značka
 * ({@see ToolMemoryBlock}); výsledek se nikdy nezkracuje.
 */
final readonly class ToolMemoryPolicy
{
    public function __construct(
        /** Z kolika posledních tahů téhož subjektu a režimu. */
        public int $turns,
        /** Nejvyšší stáří výsledku v hodinách k začátku tahu. */
        public int $maxAgeHours,
        /** Strop znaků celého bloku včetně hlaviček a značek. */
        public int $totalChars,
        /** Strop znaků jednoho výsledku; delší se nahradí značkou. */
        public int $resultChars,
    ) {
        if (min($turns, $maxAgeHours, $totalChars, $resultChars) < 1) {
            throw new InvalidArgumentException('Paměť nástrojů potřebuje kladné stropy.');
        }
    }
}
