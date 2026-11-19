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
}
