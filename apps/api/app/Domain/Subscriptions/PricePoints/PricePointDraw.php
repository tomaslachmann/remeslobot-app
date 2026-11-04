<?php

namespace App\Domain\Subscriptions\PricePoints;

use App\Domain\Subscriptions\Plans\Plan;

/**
 * Los cenového bodu: každý pilotní řemeslník dostane jeden cenový bod tarifu losem (vize §9).
 * Výchozí implementace je {@see RandomPricePointDraw}; testy dosadí pevný bod.
 */
interface PricePointDraw
{
    /** Jeden z cenových bodů tarifu ({@see Plan::pricePoints()}). */
    public function draw(Plan $plan): int;
}
