<?php

namespace App\Domain\Assistant\Fallbacks\NotStarted;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Tah nezačal (job vypršel ve frontě, selhal před založením tahu): řemeslník dostane předání vstupů bez tahu a místnost se zpracuje znovu, zákazník šablonu nedostane.
 */
final readonly class NotStartedFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::NotStarted;
    }

    public function failed(): bool
    {
        return true;
    }

    public function tellsCustomer(): bool
    {
        return false;
    }
}
