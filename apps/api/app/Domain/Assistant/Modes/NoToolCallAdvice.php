<?php

namespace App\Domain\Assistant\Modes;

/**
 * Pro režim, jehož strop volání nástrojů je jen tvrdý a výsledky nástrojů nikam netlačí
 * ({@see TurnMode::toolCallAdvice()}).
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

    public function toolCallReminder(int $calls, int $left): string
    {
        return '';
    }
}
