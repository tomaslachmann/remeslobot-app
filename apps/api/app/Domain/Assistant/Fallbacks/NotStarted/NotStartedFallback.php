<?php

namespace App\Domain\Assistant\Fallbacks\NotStarted;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Tah nezačal (job vypršel ve frontě dřív, než tah založil): úklid vstupy zapíše jako tah, který
 * hned skončí `failed` bez volání modelu. Řemeslník dostane předání, zákazník šablonu předání
 * (na vstupy už nikdo jiný neodpoví; moje rozhodnutí, implementace) a kurzor se posune.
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
        return true;
    }
}
