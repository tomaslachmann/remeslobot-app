<?php

namespace App\Domain\Assistant\Fallbacks\TurnBudget;

use App\Domain\Assistant\Budget\TurnBudget;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Vyčerpaný strop útraty tahu ({@see TurnBudget}, #1273): model tahu se už nezavolá. Jako strop volání nástrojů:
 * tah odvedl, co mohl, a skončí jako hotový (ne `failed`, ať ho řetěz selhání neopakuje a neplatí znovu); zbytek
 * předá řemeslníkovi a zákazník dostane šablonu předání.
 */
final readonly class TurnBudgetFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::TurnBudget;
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
