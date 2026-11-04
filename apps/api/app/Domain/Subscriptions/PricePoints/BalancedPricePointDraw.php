<?php

namespace App\Domain\Subscriptions\PricePoints;

use App\Domain\Subscriptions\Plans\Plan;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;
use Random\Randomizer;

/**
 * Vyvážený los (`cena-pilotu.md` §5.4: „losem, 3–4 lidé na bod“): nová firma dostane cenový bod,
 * který má zatím nejméně předplatných tarifu; mezi stejně obsazenými body rozhodne náhoda
 * (výchozí `Randomizer` je CSPRNG, testy dosadí pevné semínko).
 * Zámek tarifu do konce transakce řadí souběžné registrace, aby dvě nevzaly tentýž volný bod.
 *
 * TODO(#318): los dnes běží pro každou novou firmu napořád a vyvažuje přes všechny firmy tarifu,
 * zdroj ho ale váže na pilot (vize-v4.md:419, cena-pilotu.md:250). Otevřené otázky pro zakladatele
 * v #318: platí los jen v pilotu a co s ním po pilotu, a jak se do losu a vyvážení počítá tchán
 * s pilotem zdarma (vize-v4.md:423).
 */
final class BalancedPricePointDraw implements PricePointDraw
{
    public function __construct(private Randomizer $random = new Randomizer) {}

    public function draw(Plan $plan): int
    {
        TransactionLock::acquire('subscription_price_points', $plan->name());
        /** @var list<object{price_point: int, subscriptions: int}> $rows */
        $rows = DB::select('select price_point, subscriptions from subscription_price_point_counts(?)', [$plan->name()]);
        $used = array_column($rows, 'subscriptions', 'price_point');

        $counts = array_combine($plan->pricePoints(), array_map(fn (int $point) => $used[$point] ?? 0, $plan->pricePoints()));
        $least = array_keys($counts, min($counts));

        return $least[$this->random->getInt(0, count($least) - 1)];
    }
}
