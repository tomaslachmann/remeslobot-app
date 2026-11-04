<?php

namespace App\Domain\Subscriptions\PricePoints;

use App\Domain\Subscriptions\Plans\Plan;

/**
 * Los cenového bodu: každý pilotní řemeslník dostane jeden cenový bod tarifu losem, 3–4 lidé na
 * bod (vize §9, `cena-pilotu.md` §5.4). Výchozí implementace je {@see BalancedPricePointDraw};
 * testy dosadí pevný bod.
 */
interface PricePointDraw
{
    /** Jeden z cenových bodů tarifu ({@see Plan::pricePoints()}). */
    public function draw(Plan $plan): int;
}
