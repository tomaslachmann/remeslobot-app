<?php

namespace App\Domain\Assistant\Fallbacks\ToolLimit;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;

/**
 * Strop volání nástrojů: tah odvedl, co mohl, a skončí jako hotový; zbytek předá řemeslníkovi a zákazník dostane šablonu předání.
 */
final readonly class ToolLimitFallback implements TurnFallback
{
    public const string NAME = 'tool_limit';

    public function name(): string
    {
        return self::NAME;
    }

    public function reason(): FallbackReason
    {
        return FallbackReason::ToolLimit;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return true;
    }
}
