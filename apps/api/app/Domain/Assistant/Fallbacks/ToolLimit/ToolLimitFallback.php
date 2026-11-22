<?php

namespace App\Domain\Assistant\Fallbacks\ToolLimit;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Pojistka kol jádra (`TurnRounds`, #1274): tah odvedl, co mohl, a skončí jako hotový; zbytek předá řemeslníkovi a zákazník dostane šablonu předání.
 */
final readonly class ToolLimitFallback extends FallbackModule
{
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
