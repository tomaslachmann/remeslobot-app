<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\RecapRow;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;

/**
 * Řádky slev nabídky (zakladatel 27. 12. 2026, #2444): jediné místo, kde se sleva z nabídky počítá. Sleva je vždycky
 * řádek se zápornou částkou, do cen položek se nerozpočítává: z celé nabídky stojí na konci, z jedné položky hned pod ní.
 * Řádek má režim a sazbu DPH položek, ze kterých slevu odečítá; u nabídky s víc sazbami je řádek na každou a sleva se
 * mezi ně dělí v poměru jejich cen, haléře po dělení dostanou skupiny s největším zbytkem, při shodě ta dřív v nabídce.
 *
 * Částka řádku je nejmenší, se kterou cena skupiny (v tom, v čem se sleva počítá: s DPH, základ, nebo součet řádků)
 * klesne aspoň o svůj díl slevy. Kde cena za řádek bez DPH přesnou částku s DPH nedá (DPH se zaokrouhluje ze součtu
 * skupiny), zaplatí zákazník o haléř míň; nic se nedohání.
 *
 * Slevy se počítají od nejužší (položka) po nejširší (celá nabídka), při stejné šíři v pořadí, v jakém byly řečeny:
 * každá z ceny, jak po předchozích zůstala. Sleva, jejíž výše by na tom pořadí závisela (procenta z celé nabídky vedle
 * slevy na položku), se nezapíše: co je cena, ze které se procenta počítají, musí říct řemeslník. Sleva, jejíž cíl
 * v nabídce není (položka zmizela), zmizí s ním. Podle druhu ani cíle slevy se tu nic nevětví.
 *
 * DPH sám nepočítá: cenu skupiny dává {@see RecapRow} týmž vzorcem jako {@see DocumentTotals}.
 */
final class DiscountLines
{
    /** Kód odmítnutí: sleva nevyjde ani na haléř. */
    public const string NOTHING = 'discount_nothing';

    /** Kód odmítnutí: výše slevy závisí na tom, jestli se počítá před jinou slevou, nebo po ní. */
    public const string COMBINED = 'discount_combined';

    /**
     * @param  list<QuoteLine>  $items  položky nabídky v pořadí
     * @param  ComputedTotals  $priced  součty samotných položek ve stejném pořadí
     * @param  list<AppliedDiscount>  $discounts  slevy v pořadí, v jakém byly řečeny
     * @return array{0: list<QuoteLine>, 1: list<AppliedDiscount>} řádky nabídky i s řádky slev a slevy, jejichž cíl v nabídce je
     *
     * @throws Rejection {@see Discount::OVER_PRICE}, {@see DiscountTarget::AMBIGUOUS}, {@see self::NOTHING}, {@see self::COMBINED}
     */
    public static function of(array $items, ComputedTotals $priced, array $discounts, PriceBasis $basis): array
    {
        // Skupina rekapitulace každé položky, její režim, kód a sazba a součet řádků skupiny, jak po slevách zůstává.
        $groups = [];
        $recap = [];
        $sums = [];
        foreach ($items as $index => $item) {
            $key = "{$item->vatMode}|{$item->vatCode}";
            $groups[$index] = $key;
            $recap[$key] = [$item->vatMode, $item->vatCode, $priced->lines[$index]['vat_rate_bp']];
            $sums[$key] = ExactAmount::sum([$sums[$key] ?? 0, $priced->lines[$index]['amount']]);
        }
        $scopes = array_map(fn (AppliedDiscount $applied): array => $applied->target->scope($items), $discounts);
        $kept = array_filter($scopes);
        // Stabilně od nejužší: sleva na položku je součást ceny, ze které se počítá sleva z celé nabídky.
        uksort($kept, fn (int $a, int $b): int => count($kept[$a]) <=> count($kept[$b]) ?: $a <=> $b);
        $placed = [];
        foreach ($kept as $index => $scope) {
            $applied = $discounts[$index];
            $inside = array_filter($placed, fn (array $earlier): bool => array_diff($earlier['scope'], $scope) === []);
            $own = self::amounts(array_intersect_key($priced->lines, array_flip($scope)), array_intersect_key($groups, array_flip($scope)));
            $rows = [];
            $foreign = [];
            foreach ($inside as $earlier) {
                foreach ($earlier['rows'] as [$key, $price]) {
                    $rows[$key] = ($rows[$key] ?? 0) - $price;
                    $foreign[$key] = ($foreign[$key] ?? 0) - ($earlier['target'] == $applied->target ? 0 : $price);
                }
            }
            $price = fn (string $key, int $sum): int => $applied->discount->price($sum, RecapRow::of(...[...$recap[$key], $sum, $basis]));
            $prices = [];
            $alone = [];
            foreach ($own as $key => $amount) {
                $outside = $sums[$key] - $amount - ($rows[$key] ?? 0);
                $prices[$key] = $price($key, $sums[$key]) - $price($key, $outside);
                $alone[$key] = $price($key, $sums[$key] - ($foreign[$key] ?? 0)) - $price($key, $outside);
            }
            $reduction = $applied->discount->reduction(array_sum($prices));
            if ($reduction < 1) {
                throw new Rejection(self::NOTHING, sprintf('Sleva %s nevyjde ani na haléř.', $applied->spoken()));
            }
            if ($alone !== $prices && $applied->discount->reduction(array_sum($alone)) !== $reduction) {
                throw new Rejection(self::COMBINED, sprintf('Sleva %s a sleva na položku dohromady nejdou: není jasné, jestli se má počítat z ceny před slevou na položku, nebo po ní.', $applied->spoken()));
            }
            $lines = [];
            foreach (self::split($reduction, $prices) as $key => $part) {
                if ($part > 0) {
                    $amount = self::amount($part, $sums[$key], fn (int $sum): int => $price($key, $sum));
                    $sums[$key] -= $amount;
                    $lines[] = [$key, $amount, QuoteLine::discount($applied->title($priced->vat !== 0), -$amount, $recap[$key][0], $recap[$key][1])];
                }
            }
            $placed[] = ['scope' => $scope, 'target' => $applied->target, 'rows' => $lines];
        }
        $result = [];
        foreach ($items as $index => $item) {
            $result[] = $item;
            foreach ($placed as $discount) {
                if (end($discount['scope']) === $index) {
                    array_push($result, ...array_column($discount['rows'], 2));
                }
            }
        }

        return [$result, array_values(array_intersect_key($discounts, $kept))];
    }

    /**
     * Součty částek položek po skupinách rekapitulace, v pořadí nabídky.
     *
     * @param  array<int, array{amount: int}>  $lines
     * @param  array<int, string>  $groups
     * @return array<string, int>
     */
    private static function amounts(array $lines, array $groups): array
    {
        $amounts = [];
        foreach ($lines as $index => $line) {
            $amounts[$groups[$index]] = ($amounts[$groups[$index]] ?? 0) + $line['amount'];
        }

        return $amounts;
    }

    /**
     * Sleva `$reduction` rozdělená mezi skupiny v poměru jejich cen; součet dílů je přesně sleva.
     *
     * @param  array<string, int>  $prices
     * @return array<string, int>
     */
    private static function split(int $reduction, array $prices): array
    {
        $whole = array_sum($prices);
        $parts = [];
        $rest = [];
        foreach ($prices as $key => $price) {
            $parts[$key] = (int) bcdiv(bcmul((string) $reduction, (string) $price, 0), (string) $whole, 0);
            $rest[$key] = (int) bcmod(bcmul((string) $reduction, (string) $price, 0), (string) $whole, 0);
        }
        // Stabilní řazení: při stejném zbytku dostane haléř skupina dřív v nabídce.
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $reduction - array_sum($parts)) as $key) {
            $parts[$key]++;
        }

        return $parts;
    }

    /**
     * Nejmenší částka řádku slevy, se kterou cena skupiny se součtem řádků `$sum` klesne aspoň o `$part`.
     *
     * @param  callable(int): int  $price  cena skupiny z jejího součtu řádků, neklesající
     *
     * @param-immediately-invoked-callable $price
     *
     * @throws Rejection
     */
    private static function amount(int $part, int $sum, callable $price): int
    {
        $target = $price($sum) - $part;
        [$low, $high] = [0, $sum];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $price($sum - $middle) <= $target ? [$low, $middle] : [$middle + 1, $high];
        }

        return $low;
    }
}
