<?php

namespace App\Domain\Assistant\Modes;

/**
 * Pro režim, jehož výsledky nástrojů nikam netlačí ({@see TurnMode::toolCallAdvice()}): tah hlídá jen pojistka
 * kol jádra (`TurnRounds`, #1274).
 */
trait NoToolCallAdvice
{
    public function toolCallAdvice(): ?int
    {
        return null;
    }

    public function toolCallNotice(): string
    {
        return '';
    }

    public function toolCallReminder(int $calls): string
    {
        return '';
    }
}
