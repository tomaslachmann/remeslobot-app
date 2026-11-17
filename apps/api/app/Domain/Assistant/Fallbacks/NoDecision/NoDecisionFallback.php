<?php

namespace App\Domain\Assistant\Fallbacks\NoDecision;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Myslící tah neskončil rozhodnutím ani po vynuceném volání se schématem rozhodnutí (#1094, ADR 0044): tah je
 * hotový, režim zapíše mlčení `no_decision`. Zákazník nic nedostane, z myšlení nikdy šablonu předání.
 */
final readonly class NoDecisionFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::NoDecision;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return false;
    }
}
