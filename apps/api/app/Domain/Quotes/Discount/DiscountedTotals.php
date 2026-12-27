<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Unit;
use App\Support\Time\LocalDate;
use Closure;
use InvalidArgumentException;
use ValueError;

/**
 * Součty a obsah verze nabídky po slevě (#64, #1537): jediné místo, kde se sleva z nabídky počítá. Volby na kartě
 * slevy ({@see self::of()}) i nová verze se slevou ({@see self::content()}) vycházejí z týchž položek, takže řemeslník
 * zapíše přesně částku, kterou viděl ve volbě.
 *
 * Sleva sníží cenu za jednotku každé položky (half-up v haléřích); položky, množství a sazby zůstanou, záporná položka
 * slevy není (zakladatel 17. 12. 2026: „Snížit ceny položek (Doporučeno)“). Rozdíl proti slevě z částky každé položky,
 * který vznikne zaokrouhlením ceny za jednotku, nese v každé skupině rekapitulace (režim a kód sazby) první položka,
 * u které to jde na haléř přesně a cena za jednotku zůstane mezi 0 a původní cenou ({@see self::carrying()}): žádná
 * položka po slevě nezdraží a položka za 0 Kč cenu nedostane. Když to nejde u žádné (každá má množství, jehož násobkem
 * rozdíl není, nebo by zdražila), rozdíl zůstane a sleva se od přesného procenta liší o ty haléře. Sleva v korunách má
 * vyjít přesně, proto se rozdíl ještě rozdělí mezi ceny položek ({@see self::settled()}); když to nejde, blízkou
 * slevu, která přesně vyjde, řekne {@see self::reachable()}. Rekapitulaci, DPH i zaokrouhlení hotovosti udělá {@see DocumentTotals}. Položky převádí {@see QuoteLine::forTotals()} se všemi jeho
 * kontrolami a sazby jsou ze snímku verze (`quote_lines.vat_rate_bp`), ne z dnešní tabulky sazeb, takže nulová sleva
 * dá přesně součty, které zákazník dostal.
 *
 * Položka po slevě si drží cenu před ní (`price_before_discount`). S `$beforeDiscount` se počítá z ní, takže nová sleva
 * dřívější nahradí a neodečte se znovu (#47); bez něj z cen verze, jak jsou.
 */
final class DiscountedTotals
{
    /** @throws Rejection když verzi nejde spočítat (položka, sazba, částka mimo rozsah) nebo je sleva větší než cena */
    public static function of(QuoteRevision $revision, Discount $discount, bool $beforeDiscount = false): ComputedTotals
    {
        return self::computed($revision, $discount, $beforeDiscount)[1];
    }

    /**
     * Součty verze bez nové slevy; s `$beforeDiscount` i bez té, kterou už nese.
     *
     * @throws Rejection jako {@see self::of()}
     */
    public static function undiscounted(QuoteRevision $revision, bool $beforeDiscount = false): ComputedTotals
    {
        return self::readable(fn (): ComputedTotals => self::original($revision, $beforeDiscount)[1]);
    }

    /**
     * Obsah nové verze se slevou `$discount` z verze `$revision`: tytéž položky ve stejném pořadí se sníženou cenou za
     * jednotku. Den plnění, platnost, základ ceny a způsob platby zůstávají z verze, aby sazby a zaokrouhlení vyšly
     * stejně jako ve volbě.
     *
     * @throws Rejection jako {@see self::of()}
     */
    public static function content(QuoteRevision $revision, Discount $discount, bool $beforeDiscount = false): QuoteContent
    {
        $lines = self::computed($revision, $discount, $beforeDiscount)[0];

        return new QuoteContent($lines, $revision->price_basis, $revision->taxable_date, $revision->valid_until, PaymentMethod::from($revision->payment_method));
    }

    /**
     * Sleva, kterou z verze jde odečíst na haléř přesně: chtěná, a když s ní to nejde, blízká. Ceny za jednotku jsou
     * v haléřích, takže ne každá částka vyjde (20 m² umí jen násobky 20 haléřů, u jedné sazby DPH některé částky nejsou
     * vůbec). `null`, když je nejblíž cena beze slevy: sleva o haléř z tisíce kusů.
     *
     * @throws Rejection jako {@see self::of()}
     */
    public static function reachable(QuoteRevision $revision, Discount $discount, bool $beforeDiscount = false): ?Discount
    {
        $whole = self::undiscounted($revision, $beforeDiscount);
        // Blízká sleva má jiný poměr, takže se ověří stejným výpočtem jako ta chtěná.
        foreach (range(1, 3) as $ignored) {
            $after = self::of($revision, $discount, $beforeDiscount);
            if (in_array($discount->target($whole), [null, $discount->price($after)], true)) {
                return $discount;
            }
            $discount = $discount->reached($whole, $after);
            if ($discount === null) {
                return null;
            }
        }

        return null;
    }

    /** Je ve verzi položka snížená slevou? */
    public static function isDiscounted(QuoteRevision $revision): bool
    {
        return array_any($revision->lines(), fn (array $row): bool => ($row['price_before_discount'] ?? null) !== null);
    }

    /**
     * Položky verze; s `$beforeDiscount` za ceny před slevou, kterou nesou.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(QuoteRevision $revision, bool $beforeDiscount): array
    {
        return array_map(fn (array $row): array => $beforeDiscount && isset($row['price_before_discount']) ? [...$row, 'unit_price' => $row['price_before_discount']] : $row, $revision->lines());
    }

    /**
     * Položky verze po slevě a jejich součty.
     *
     * @return array{list<QuoteLine>, ComputedTotals}
     *
     * @throws Rejection
     */
    private static function computed(QuoteRevision $revision, Discount $discount, bool $beforeDiscount): array
    {
        return self::readable(function () use ($revision, $discount, $beforeDiscount): array {
            [$original, $whole, $rates] = self::original($revision, $beforeDiscount);
            $lines = self::discounted($original, $discount->share($whole));
            $totals = self::totals($revision, $rates, $lines);
            $target = $discount->target($whole);

            return $target === null || $discount->price($totals) === $target ? [$lines, $totals] : self::settled($revision, $rates, $original, $lines, $discount, $target);
        });
    }

    /**
     * Položky verze před slevou, jejich součty a sazby.
     *
     * @return array{list<QuoteLine>, ComputedTotals, VatRateSchedule}
     *
     * @throws Rejection|InvalidArgumentException|ValueError
     */
    private static function original(QuoteRevision $revision, bool $beforeDiscount): array
    {
        $rows = self::rows($revision, $beforeDiscount);
        $rates = self::snapshotRates($rows, LocalDate::fromString($revision->taxable_date));
        $lines = array_map(self::line(...), $rows);

        return [$lines, self::totals($revision, $rates, $lines), $rates];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $compute
     *
     * @param-immediately-invoked-callable $compute
     *
     * @return T
     *
     * @throws Rejection když verze nemá tvar, který jde spočítat
     */
    private static function readable(Closure $compute): mixed
    {
        try {
            return $compute();
        } catch (InvalidArgumentException|ValueError) {
            throw new Rejection('invalid_quote_revision', 'Verzi nabídky nejde přečíst pro výpočet.');
        }
    }

    /**
     * Součty položek `$lines` za podmínek verze (den plnění, základ ceny, způsob platby).
     *
     * @param  list<QuoteLine>  $lines
     *
     * @throws Rejection|InvalidArgumentException|ValueError
     */
    private static function totals(QuoteRevision $revision, VatRateSchedule $rates, array $lines): ComputedTotals
    {
        return DocumentTotals::compute(array_map(fn (QuoteLine $line): LineItem => $line->forTotals(), $lines), $revision->price_basis, LocalDate::fromString($revision->taxable_date), PaymentMethod::from($revision->payment_method), $rates);
    }

    /**
     * Dožene haléře, o které slevu míjí zaokrouhlení cen za jednotku a DPH, cenami položek ({@see ExactPrices}). Vrátí první
     * rozdělení, se kterým vyjde přesně `$target`; když žádné není, nejbližší, při stejném rozdílu to levnější pro zákazníka.
     *
     * @param  list<QuoteLine>  $original  položky před slevou
     * @param  list<QuoteLine>  $lines  položky po slevě
     * @return array{list<QuoteLine>, ComputedTotals}
     *
     * @throws Rejection|InvalidArgumentException|ValueError
     */
    private static function settled(QuoteRevision $revision, VatRateSchedule $rates, array $original, array $lines, Discount $discount, int $target): array
    {
        $best = [$lines, self::totals($revision, $rates, $lines)];
        $rank = fn (ComputedTotals $totals): int => abs($target - $discount->price($totals)) * 2 - ($discount->price($totals) < $target ? 1 : 0);
        $weights = [];
        $prices = [];
        foreach ($lines as $index => $line) {
            // O kolik pohne cenou nabídky položka téže sazby za milion haléřů: DPH tak zná dál jen `DocumentTotals`.
            $weight = $weights["{$line->vatMode}|{$line->vatCode}"] ??= $discount->price(self::totals($revision, $rates, [new QuoteLine($line->name, '1', $line->unit, ExactPrices::WEIGHT_UNIT, $line->vatMode, $line->vatCode, $line->origin)]));
            $prices[] = ['price' => $line->unitPrice, 'max' => $original[$index]->unitPrice, 'thousandths' => self::thousandths($line), 'weight' => $weight];
        }
        foreach (ExactPrices::candidates($prices, $target - $discount->price($best[1])) as $candidate) {
            $moved = array_map(fn (QuoteLine $line, int $price, QuoteLine $before): QuoteLine => self::priced($line, $price, $before->unitPrice), $lines, $candidate, $original);
            $totals = self::totals($revision, $rates, $moved);
            $best = $rank($totals) < $rank($best[1]) ? [$moved, $totals] : $best;
            if ($discount->price($totals) === $target) {
                break;
            }
        }

        return $best;
    }

    /**
     * Položky `$original` se sníženou cenou za jednotku a s rozdílem zaokrouhlení na jedné položce každé skupiny.
     *
     * @param  list<QuoteLine>  $original
     * @param  array{int, int}  $share  {@see Discount::share()}
     * @return list<QuoteLine>
     *
     * @throws Rejection
     */
    private static function discounted(array $original, array $share): array
    {
        $lines = [];
        $groups = [];
        foreach ($original as $index => $line) {
            $item = $line->forTotals();
            $lines[$index] = self::priced($line, ExactAmount::mulDiv($line->unitPrice, ...$share), $line->unitPrice);
            $key = "{$item->vatMode}|{$item->vatCode}";
            $groups[$key]['lines'][] = $index;
            $groups[$key]['residue'] = ExactAmount::sum([$groups[$key]['residue'] ?? 0, ExactAmount::mulDiv($item->amount(), ...$share), -$lines[$index]->forTotals()->amount()]);
        }
        foreach ($groups as $group) {
            foreach ($group['residue'] === 0 ? [] : $group['lines'] as $index) {
                $carried = self::carrying($lines[$index], $group['residue'], $original[$index]->unitPrice);
                if ($carried !== null) {
                    $lines[$index] = $carried;
                    break;
                }
            }
        }

        return array_values($lines);
    }

    /**
     * Položka `$line` s cenou za jednotku, při které je její částka přesně o `$residue` vyšší, nebo `null`, když taková
     * cena není (množství, jehož násobkem rozdíl není) nebo by byla záporná či vyšší než původní cena `$originalPrice`.
     *
     * @throws Rejection
     */
    private static function carrying(QuoteLine $line, int $residue, int $originalPrice): ?QuoteLine
    {
        $target = ExactAmount::sum([$line->forTotals()->amount(), $residue]);
        $thousandths = self::thousandths($line);
        if ($thousandths <= 0) {
            return null;
        }
        $price = ExactAmount::mulDiv($target, 1000, $thousandths);
        foreach ([$price, $price - 1, $price + 1] as $candidate) {
            $carried = self::priced($line, $candidate, $originalPrice);
            if ($candidate >= 0 && $candidate <= $originalPrice && $carried->forTotals()->amount() === $target) {
                return $carried;
            }
        }

        return null;
    }

    /** Množství v tisícinách jednotky. */
    private static function thousandths(QuoteLine $line): int
    {
        /** @var numeric-string $quantity tvar ověřil `forTotals()` */
        $quantity = $line->quantity;

        return (int) bcmul($quantity, '1000', 0);
    }

    /** Položka `$line` s cenou za jednotku `$unitPrice` po slevě z `$originalPrice`, jinak beze změny. */
    private static function priced(QuoteLine $line, int $unitPrice, int $originalPrice): QuoteLine
    {
        return new QuoteLine($line->name, $line->quantity, $line->unit, $unitPrice, $line->vatMode, $line->vatCode, $line->origin, $line->priceListItemId, $line->vatEstimated, $originalPrice);
    }

    /**
     * Řádek `quote_lines` jako vstup položky.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws InvalidArgumentException|ValueError
     */
    private static function line(array $row): QuoteLine
    {
        $vatCode = $row['vat_code'] ?? null;
        $item = $row['price_list_item_id'] ?? null;

        return new QuoteLine(self::text($row, 'name'), self::text($row, 'quantity'), Unit::from(self::text($row, 'unit')), self::number($row, 'unit_price'), self::text($row, 'vat_mode'), is_string($vatCode) ? $vatCode : null, self::text($row, 'origin'), is_string($item) ? $item : null, ($row['vat_estimated'] ?? false) === true);
    }

    /**
     * Sazby, jak je verze uložila, platné v den plnění verze.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private static function snapshotRates(array $rows, LocalDate $date): VatRateSchedule
    {
        $rates = [];
        foreach ($rows as $row) {
            $code = $row['vat_code'] ?? null;
            $rate = $row['vat_rate_bp'] ?? null;
            if (is_string($code) && is_int($rate)) {
                $rates[$code] = ['code' => $code, 'rate_bp' => $rate, 'valid_from' => (string) $date, 'valid_until' => null];
            }
        }

        return new VatRateSchedule(array_values($rates));
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws InvalidArgumentException
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_string($value) ? $value : throw new InvalidArgumentException("Sloupec {$column} položky nabídky není text.");
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws InvalidArgumentException
     */
    private static function number(array $row, string $column): int
    {
        $value = $row[$column] ?? null;

        return is_int($value) ? $value : throw new InvalidArgumentException("Sloupec {$column} položky nabídky není celé číslo.");
    }
}
