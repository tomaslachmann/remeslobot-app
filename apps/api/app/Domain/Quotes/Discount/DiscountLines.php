<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\RecapRow;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Quotes\Content\QuoteLine;
use App\Support\Time\LocalDate;

/**
 * Řádky slev nabídky i faktury (zakladatel 27. 12. 2026, #2444, #2563): jediné místo, kde se sleva počítá. Sleva je vždycky
 * řádek se zápornou částkou, do cen položek se nerozpočítává: z celé nabídky stojí na konci, z jedné položky hned pod ní.
 * Řádek má režim a sazbu DPH položek, ze kterých slevu odečítá; u nabídky s víc sazbami je řádek na každou a sleva se
 * mezi ně dělí v poměru jejich cen, haléře po dělení dostanou skupiny s největším zbytkem, při shodě ta dřív v nabídce.
 *
 * Částka řádku je nejmenší, se kterou cena skupiny (v tom, v čem se sleva počítá: s DPH, základ, nebo součet řádků)
 * klesne aspoň o svůj díl slevy. Kde cena za řádek bez DPH přesnou částku s DPH nedá (DPH se zaokrouhluje ze součtu
 * skupiny), zaplatí zákazník o haléř míň; nic se nedohání.
 *
 * Slevy se počítají od nejužší (položka) po nejširší (celá nabídka), při stejné šíři v pořadí, v jakém byly řečeny:
 * každá z ceny, jak po předchozích zůstala; procenta i koruny z celé nabídky se tak počítají z ceny po slevách na
 * položky (zakladatel 27. 12. 2026). Sleva, jejíž cíl v nabídce není (položka zmizela), zmizí s ním. Řádky slevy
 * rozdělené mezi víc sazeb mají sazbu v názvu. Podle druhu ani cíle slevy se tu nic nevětví.
 *
 * Sleva, kterou mezi sazby rozdělila už přijatá nabídka ({@see AppliedDiscount::splitByRate()}, #2563), se na faktuře podruhé
 * nedělí: každý díl se odečte ze svých položek, v sazbě, kterou mají teď.
 *
 * DPH sám nepočítá: cenu skupiny dává {@see RecapRow} týmž vzorcem jako {@see DocumentTotals}.
 */
final class DiscountLines
{
    /** Kód odmítnutí: sleva nevyjde ani na haléř. */
    public const string NOTHING = 'discount_nothing';

    /**
     * Řádky dokladu i s řádky slev, jejich součty a slevy, které na dokladu zůstaly: jediný přechod od položek a toho,
     * co řemeslník řekl, k řádkům a částkám, pro verzi nabídky (`QuoteContent`) i koncept faktury (`DraftLines`, #2563).
     * Bez slev vrátí položky a jejich součty beze změny.
     *
     * @param  list<QuoteLine>  $items  položky v pořadí
     * @param  ComputedTotals  $priced  součty samotných položek ve stejném pořadí
     * @param  array<int, AppliedDiscount>  $discounts  slevy v pořadí, v jakém byly řečeny; klíč je pořadí (od 0), které nese řádek slevy
     * @return array{0: list<QuoteLine>, 1: ComputedTotals, 2: array<int, AppliedDiscount>} slevy, které na dokladu zůstaly, s původním klíčem
     *
     * @throws Rejection {@see Discount::OVER_PRICE}, {@see self::NOTHING} a odmítnutí výpočtu (`DocumentTotals`)
     */
    public static function applied(array $items, ComputedTotals $priced, array $discounts, string $priceBasis, LocalDate $taxableDate, PaymentMethod $method, VatRateSchedule $rates): array
    {
        if ($discounts === []) {
            return [$items, $priced, []];
        }
        [$rows, $kept] = self::of($items, $priced, $discounts, PriceBases::registered()->get($priceBasis));
        $lines = array_map(fn (QuoteLine $row): LineItem => new LineItem($row->quantity, $row->unitPrice, $row->vatMode, $row->vatCode), $rows);

        return [$rows, DocumentTotals::compute($lines, $priceBasis, $taxableDate, $method, $rates), $kept];
    }

    /**
     * @param  list<QuoteLine>  $items  položky nabídky v pořadí
     * @param  ComputedTotals  $priced  součty samotných položek ve stejném pořadí
     * @param  array<int, AppliedDiscount>  $discounts  slevy v pořadí, v jakém byly řečeny; klíč je pořadí (od 0), které nese řádek slevy
     * @return array{0: list<QuoteLine>, 1: array<int, AppliedDiscount>} řádky nabídky i s řádky slev a slevy, jejichž cíl v nabídce je, s původním klíčem
     *
     * @throws Rejection {@see Discount::OVER_PRICE}, {@see self::NOTHING}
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
        // Ze slevy, kterou mezi sazby rozdělila nabídka, platí na doklad jen díly, jejichž položky na něm jsou.
        $divided = array_find($discounts, fn (AppliedDiscount $applied): bool => $applied->shares !== null);
        $shares = array_map(fn (QuoteLine $item): ?string => $divided?->shareOf($item->key, $item->vatCode), $items);
        $discounts = array_filter(array_map(fn (AppliedDiscount $applied): ?AppliedDiscount => $applied->within($shares), $discounts));
        $scopes = array_map(fn (AppliedDiscount $applied): array => $applied->target->scope($items), $discounts);
        $kept = array_filter($scopes);
        // Stabilně od nejužší: sleva na položku je součást ceny, ze které se počítá sleva z celé nabídky.
        uksort($kept, fn (int $a, int $b): int => count($kept[$a]) <=> count($kept[$b]) ?: $a <=> $b);
        $placed = [];
        foreach ($kept as $index => $scope) {
            $applied = $discounts[$index];
            $price = fn (string $key, int $sum): int => $applied->discount->price($sum, RecapRow::of(...[...$recap[$key], $sum, $basis]));
            $cuts = [];
            foreach (self::portions($applied, $scope, $shares) as [$portion, $within, $share]) {
                $own = self::amounts(array_intersect_key($priced->lines, array_flip($within)), array_intersect_key($groups, array_flip($within)));
                $rows = [];
                foreach (array_filter($placed, fn (array $earlier): bool => array_diff($earlier['scope'], $within) === []) as $earlier) {
                    foreach ($earlier['rows'] as [$key, $reduced]) {
                        $rows[$key] = ($rows[$key] ?? 0) - $reduced;
                    }
                }
                $prices = [];
                foreach ($own as $key => $amount) {
                    $outside = $sums[$key] - $amount - ($rows[$key] ?? 0);
                    // Sleva z celé nabídky řečená dřív snížila i cenu dílu: víc, než ve skupině zbývá, odečíst nejde.
                    $prices[$key] = min($price($key, $sums[$key]) - $price($key, $outside), $price($key, $sums[$key]));
                }
                $reduction = $portion->discount->reduction(array_sum($prices), $portion->spoken($items));
                if ($reduction < 1) {
                    throw new Rejection(self::NOTHING, sprintf('Sleva %s nevyjde ani na haléř.', $portion->spoken($items)));
                }
                foreach (array_filter(self::split($reduction, $prices)) as $key => $part) {
                    $amount = self::amount($part, $sums[$key], fn (int $sum): int => $price($key, $sum));
                    $sums[$key] -= $amount;
                    $cuts[] = [$key, $amount, $part, $share];
                }
            }
            $rates = count(array_unique(array_column($cuts, 0)));
            $lines = [];
            foreach ($cuts as [$key, $amount, $part, $share]) {
                // Sleva ve víc sazbách má sazbu v názvu, jak ji tiskne doklad; režim bez sazby svůj popis a řádek v něm
                // DPH nemá, takže „s DPH“ nenese (zakladatel 27. 12. 2026: „Bez „s DPH““).
                $mode = VatModes::registered()->get($recap[$key][0]);
                $printed = $mode->printedRate($recap[$key][2]);
                // Dva díly, které po opravě sazby sešly v jedné, by se jmenovaly stejně: každý říká svou částku.
                $named = count($cuts) > $rates ? $applied->reducedTo($part) ?? $applied : $applied;
                $title = $named->title($priced->vat !== 0 && $printed !== null, $items, $rates > 1 ? $printed ?? $mode->printedLabel() : null);
                $lines[] = [$key, $amount, QuoteLine::discount($title, -$amount, $recap[$key][0], $recap[$key][1], $applied->target->itemKey(), $index + 1, $part, $share ?? ($applied->target->itemKey() === null ? null : $shares[$scope[0]]))];
            }
            $placed[] = ['scope' => $scope, 'rows' => $lines];
        }
        $result = [];
        foreach ($items as $index => $item) {
            $result[] = $divided === null ? $item : $item->inShare($shares[$index]);
            foreach ($placed as $discount) {
                if (end($discount['scope']) === $index) {
                    array_push($result, ...array_column($discount['rows'], 2));
                }
            }
        }

        return [$result, array_intersect_key($discounts, $kept)];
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
     * Části slevy `$applied`, které se počítají zvlášť, každá ze svých položek: díly, na které ji rozdělila přijatá nabídka, jinak
     * celá sleva z `$scope`.
     *
     * @param  list<int>  $scope  pořadí položek, na které sleva platí
     * @param  array<int, string|null>  $shares  díl každé položky
     * @return list<array{AppliedDiscount, list<int>, string|null}> část slevy, pořadí jejích položek a díl
     */
    private static function portions(AppliedDiscount $applied, array $scope, array $shares): array
    {
        if ($applied->shares === null) {
            return [[$applied, $scope, null]];
        }
        $portions = [];
        foreach ($applied->shares as $share => $left) {
            $portion = $applied->reducedTo($left);
            if ($portion !== null) {
                $portions[] = [$portion, array_values(array_filter($scope, fn (int $index): bool => $shares[$index] === $share)), $share];
            }
        }

        return $portions;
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
