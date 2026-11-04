<?php

namespace App\Domain\Subscriptions\PricePoints;

use App\Domain\Subscriptions\Plans\Plan;

/** Los z CSPRNG: každý cenový bod tarifu má stejnou šanci. */
final class RandomPricePointDraw implements PricePointDraw
{
    public function draw(Plan $plan): int
    {
        $points = $plan->pricePoints();

        return $points[random_int(0, count($points) - 1)];
    }
}
