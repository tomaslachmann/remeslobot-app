<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBasis;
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
 * rozdíl není, nebo by zdražila), rozdíl zůstane a sleva se od přesného procenta liší o ty haléře. Rekapitulaci, DPH
 * i zaokrouhlení hotovosti udělá {@see DocumentTotals}. Položky převádí {@see QuoteLine::forTotals()} se všemi jeho
 * kontrolami a sazby jsou ze snímku verze (`quote_lines.vat_rate_bp`), ne z dnešní tabulky sazeb, takže nulová sleva
 * dá přesně součty, které zákazník dostal.
 *
 * Položka po slevě si drží cenu před ní (`price_before_discount`). S `$beforeDiscount` se počítá z ní, takže nová sleva
 * dřívější nahradí a neodečte se znovu (#47); bez něj z cen verze, jak jsou.
 */
final class DiscountedTotals
{
    /**
     * @param  int  $discountBp  sleva v setinách procenta, 0 až 10000
     *
     * @throws Rejection když verzi nejde spočítat (položka, sazba, částka mimo rozsah)
     */
    public static function of(QuoteRevision $revision, int $discountBp, bool $beforeDiscount = false): ComputedTotals
    {
        if ($discountBp < 0 || $discountBp > PriceBasis::WHOLE_BP) {
            throw new Rejection('invalid_discount', 'Sleva je od 0 do 10000 setin procenta.');
        }
        $rows = self::rows($revision, $beforeDiscount);
        try {
            $date = LocalDate::fromString($revision->taxable_date);
            $payment = PaymentMethod::from($revision->payment_method);
            $lines = array_map(fn (QuoteLine $line): LineItem => $line->forTotals(), self::discounted($rows, $discountBp));
        } catch (InvalidArgumentException|ValueError) {
            throw new Rejection('invalid_quote_revision', 'Verzi nabídky nejde přečíst pro výpočet.');
        }

        return DocumentTotals::compute($lines, $revision->price_basis, $date, $payment, self::snapshotRates($rows, $date));
    }

    /**
     * Obsah nové verze se slevou `$discountBp` z verze `$revision`: tytéž položky ve stejném pořadí se sníženou cenou za
     * jednotku. Den plnění, platnost, základ ceny a způsob platby zůstávají z verze, aby sazby a zaokrouhlení vyšly
     * stejně jako ve volbě.
     *
     * @param  int  $discountBp  sleva v setinách procenta, 1 až 10000
     *
     * @throws Rejection když verzi nejde spočítat nebo je sleva mimo rozsah
     */
    public static function content(QuoteRevision $revision, int $discountBp, bool $beforeDiscount = false): QuoteContent
    {
        if ($discountBp < 1 || $discountBp > PriceBasis::WHOLE_BP) {
            throw new Rejection('invalid_discount', 'Sleva do nabídky je od 1 do 10000 setin procenta.');
        }
        try {
            $lines = self::discounted(self::rows($revision, $beforeDiscount), $discountBp);
            $payment = PaymentMethod::from($revision->payment_method);
        } catch (InvalidArgumentException|ValueError) {
            throw new Rejection('invalid_quote_revision', 'Verzi nabídky nejde přečíst pro výpočet.');
        }

        return new QuoteContent($lines, $revision->price_basis, $revision->taxable_date, $revision->valid_until, $payment);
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
     * Položky `$rows` se sníženou cenou za jednotku a s rozdílem zaokrouhlení na jedné položce každé skupiny.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<QuoteLine>
     *
     * @throws Rejection|InvalidArgumentException|ValueError
     */
    private static function discounted(array $rows, int $discountBp): array
    {
        $lines = [];
        $original = [];
        $groups = [];
        foreach ($rows as $index => $row) {
            $line = self::line($row);
            $original[$index] = $line->unitPrice;
            $item = $line->forTotals();
            $lines[$index] = self::priced($line, self::lowered($line->unitPrice, $discountBp), $line->unitPrice);
            $key = "{$item->vatMode}|{$item->vatCode}";
            $groups[$key]['lines'][] = $index;
            $groups[$key]['residue'] = ExactAmount::sum([$groups[$key]['residue'] ?? 0, self::lowered($item->amount(), $discountBp), -$lines[$index]->forTotals()->amount()]);
        }
        foreach ($groups as $group) {
            foreach ($group['residue'] === 0 ? [] : $group['lines'] as $index) {
                $carried = self::carrying($lines[$index], $group['residue'], $original[$index]);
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
        /** @var numeric-string $quantity tvar ověřil `forTotals()` */
        $quantity = $line->quantity;
        $thousandths = (int) bcmul($quantity, '1000', 0);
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

    /** @throws Rejection */
    private static function lowered(int $amount, int $discountBp): int
    {
        return ExactAmount::mulDiv($amount, PriceBasis::WHOLE_BP - $discountBp, PriceBasis::WHOLE_BP);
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
