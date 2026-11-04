<?php

namespace App\Domain\Subscriptions\PricePoints;

use App\Domain\Subscriptions\Plans\Plan;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;

/**
 * Vyvážený los (`cena-pilotu.md` §5.4: „losem, 3–4 lidé na bod“): nová firma dostane cenový bod,
 * který má zatím nejméně předplatných tarifu; mezi stejně obsazenými body rozhodne CSPRNG.
 * Zámek tarifu do konce transakce řadí souběžné registrace, aby dvě nevzaly tentýž volný bod.
 */
final class BalancedPricePointDraw implements PricePointDraw
{
    public function draw(Plan $plan): int
    {
        TransactionLock::acquire('subscription_price_points', $plan->name());
        /** @var list<object{price_point: int, subscriptions: int}> $rows */
        $rows = DB::select('select price_point, subscriptions from subscription_price_point_counts(?)', [$plan->name()]);
        $used = array_column($rows, 'subscriptions', 'price_point');

        $counts = array_combine($plan->pricePoints(), array_map(fn (int $point) => $used[$point] ?? 0, $plan->pricePoints()));
        $least = array_keys($counts, min($counts));

        return $least[random_int(0, count($least) - 1)];
    }
}
