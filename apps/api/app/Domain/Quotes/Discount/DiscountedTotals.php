<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenPercent;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Unit;
use App\Support\Time\LocalDate;
use InvalidArgumentException;
use ValueError;

/**
 * Součty verze nabídky po slevě (#64): jediné místo, kde se sleva z nabídky počítá. Budoucí příkaz slevy musí
 * počítat touto metodou, aby řemeslník zapsal přesně částku, kterou viděl ve volbě.
 *
 * Sleva zmenší částku každé položky (half-up v haléřích) a položka zůstane ve své sazbě DPH; rekapitulaci, DPH
 * i zaokrouhlení hotovosti udělá {@see DocumentTotals}. Položky převádí {@see QuoteLine::forTotals()} se všemi
 * jeho kontrolami a sazby jsou ze snímku verze (`quote_lines.vat_rate_bp`), ne z dnešní tabulky sazeb, takže
 * nulová sleva dá přesně součty, které zákazník dostal.
 *
 * Nová verze se slevou (#1537, zakladatel 25. 11. 2026: „Nová verze a karta (Doporučeno)“) nese položky verze beze změny
 * a slevu jako zápornou položku „Sleva 10 %“ za každou skupinu rekapitulace ({@see self::content()}). DPH se počítá ze
 * součtu skupiny ({@see DocumentTotals}), takže záporná položka ve výši slevy skupiny dá přesně součty {@see self::of()}.
 */
final class DiscountedTotals
{
    /** Původ záporné položky slevy: slevu zvolil řemeslník, je to jeho řečená cena. */
    private const string DISCOUNT_ORIGIN = 'said';

    /**
     * @param  int  $discountBp  sleva v setinách procenta, 0 až 10000
     *
     * @throws Rejection když verzi nejde spočítat (položka, sazba, částka mimo rozsah)
     */
    public static function of(QuoteRevision $revision, int $discountBp): ComputedTotals
    {
        if ($discountBp < 0 || $discountBp > PriceBasis::WHOLE_BP) {
            throw new Rejection('invalid_discount', 'Sleva je od 0 do 10000 setin procenta.');
        }
        $rows = $revision->lines();
        try {
            $date = LocalDate::fromString($revision->taxable_date);
            $payment = PaymentMethod::from($revision->payment_method);
            $lines = array_map(fn (array $row): LineItem => self::discounted(self::line($row)->forTotals(), $discountBp), $rows);
        } catch (InvalidArgumentException|ValueError) {
            throw new Rejection('invalid_quote_revision', 'Verzi nabídky nejde přečíst pro výpočet.');
        }

        return DocumentTotals::compute($lines, $revision->price_basis, $date, $payment, self::snapshotRates($rows, $date));
    }

    /**
     * Obsah nové verze se slevou `$discountBp` z verze `$revision`: její položky ve stejném pořadí a za každou skupinu
     * rekapitulace (režim a kód sazby) záporná položka paušálem ve výši slevy té skupiny, tedy rozdílu součtů položek
     * po slevě ({@see self::discounted()}) a před ní; skupina se slevou nula položku nedostane. Den plnění, platnost,
     * základ ceny a způsob platby zůstávají z verze, aby sazby a zaokrouhlení vyšly stejně jako ve volbě.
     *
     * @param  int  $discountBp  sleva v setinách procenta, 1 až 10000
     *
     * @throws Rejection když verzi nejde spočítat nebo je sleva mimo rozsah
     */
    public static function content(QuoteRevision $revision, int $discountBp): QuoteContent
    {
        if ($discountBp < 1 || $discountBp > PriceBasis::WHOLE_BP) {
            throw new Rejection('invalid_discount', 'Sleva do nabídky je od 1 do 10000 setin procenta.');
        }
        $lines = [];
        $groups = [];
        try {
            foreach ($revision->lines() as $row) {
                $line = self::line($row, ($row['vat_estimated'] ?? false) === true);
                $item = $line->forTotals();
                $key = "{$item->vatMode}|{$item->vatCode}";
                $groups[$key] ??= ['mode' => $item->vatMode, 'code' => $item->vatCode, 'amount' => 0];
                $groups[$key]['amount'] = ExactAmount::sum([$groups[$key]['amount'], self::discounted($item, $discountBp)->amount(), -$item->amount()]);
                $lines[] = $line;
            }
            $name = 'Sleva '.SpokenPercent::of($discountBp);
            foreach ($groups as $group) {
                if ($group['amount'] !== 0) {
                    $lines[] = new QuoteLine($name, '1', Unit::LumpSum, $group['amount'], $group['mode'], $group['code'], self::DISCOUNT_ORIGIN);
                }
            }
            $payment = PaymentMethod::from($revision->payment_method);
        } catch (InvalidArgumentException|ValueError) {
            throw new Rejection('invalid_quote_revision', 'Verzi nabídky nejde přečíst pro výpočet.');
        }

        return new QuoteContent($lines, $revision->price_basis, $revision->taxable_date, $revision->valid_until, $payment);
    }

    /** @throws Rejection */
    private static function discounted(LineItem $line, int $discountBp): LineItem
    {
        return new LineItem('1', ExactAmount::mulDiv($line->amount(), PriceBasis::WHOLE_BP - $discountBp, PriceBasis::WHOLE_BP), $line->vatMode, $line->vatCode);
    }

    /**
     * Řádek `quote_lines` jako vstup položky.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws InvalidArgumentException|ValueError
     */
    private static function line(array $row, bool $vatEstimated = false): QuoteLine
    {
        $vatCode = $row['vat_code'] ?? null;
        $item = $row['price_list_item_id'] ?? null;

        return new QuoteLine(self::text($row, 'name'), self::text($row, 'quantity'), Unit::from(self::text($row, 'unit')), self::number($row, 'unit_price'), self::text($row, 'vat_mode'), is_string($vatCode) ? $vatCode : null, self::text($row, 'origin'), is_string($item) ? $item : null, $vatEstimated);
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
