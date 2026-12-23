<?php

namespace App\Domain\Assistant\Fallbacks\ModelUnavailable;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;
use App\Domain\Assistant\Outage\ModelOutage;

/**
 * Model neodpovídal déle, než tah čeká ({@see ModelOutage}, #83): tah skončí jako neúspěšný a řemeslník dostane předání
 * s tím, co zůstalo nevyřízené. Zákazník nedostane nic, ani šablonu předání: při výpadku modelu zákazníkům nic neodchází.
 */
final readonly class ModelUnavailableFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::ModelUnavailable;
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
