<?php

namespace App\Domain\Documents\CreditNotes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Units\Unit;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Obsah dobropisu (CONTEXT: Dobropis; #54): zrcadlo položek vystavené faktury, které se opravují, se zápornými
 * částkami. Oprava položky je buď množství (`quantity`: „o hodinu víc“ = 1 hodina té položky za její cenu), nebo
 * částka (`amount`: sleva z položky jako paušál). Položka dobropisu nese název, režim, kód a sazbu DPH opravované
 * položky, peníze počítá jen {@see DocumentTotals}.
 *
 * Sazba je ta, kterou položka faktury zapečetila ke dni plnění faktury (§ 42 odst. 7 písm. a ZDPH), ne sazba ke
 * dni dobropisu; dobropis sám má den plnění `$taxableDate` (den opravy). Základ ceny je faktury. Způsob platby a účet dodavatele jsou
 * faktury, lhůta je vstup.
 *
 * @phpstan-import-type ContentLine from DocumentContent
 *
 * @phpstan-type Correction array{line: int, quantity: string|null, amount: int|null}
 */
final class CreditNoteContent
{
    /**
     * @param  Document  $invoice  vystavená faktura, kterou dobropis opravuje
     * @param  list<Correction>  $corrections  `line` je pořadí položky na faktuře (od 1); vyplněné je právě jedno z `quantity` a `amount`
     *
     * @throws Rejection `invalid_correction`, `correction_exceeds_line`, `invalid_due_term`
     */
    public static function of(Document $invoice, array $corrections, int $dueDays, LocalDate $taxableDate): DocumentContent
    {
        if ($invoice->state !== Document::ISSUED || $invoice->taxable_date === null || $invoice->payment_method === null || $invoice->price_basis === null || ! is_array($invoice->totals['lines'] ?? null)) {
            throw new LogicException('Dobropis opravuje jen vystavenou fakturu.');
        }
        if ($corrections === []) {
            throw new Rejection('invalid_correction', 'Dobropis potřebuje aspoň jednu opravenou položku.');
        }
        /** @var array<int, array{name: string, quantity: numeric-string, unit: string, unit_price: int, vat_code: string|null, vat_mode: string, vat_rate_bp: int, origin: string, price_list_item_id: string|null}> $invoiceLines */
        $invoiceLines = DB::table('document_lines')->where('document_id', $invoice->id)->orderBy('position')
            ->get(['position', 'name', 'quantity', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id'])
            ->keyBy('position')->map(fn (object $line) => (array) $line)->all();
        /** @var list<array{amount: int}> $invoiceAmounts */
        $invoiceAmounts = $invoice->totals['lines'];
        usort($corrections, fn (array $a, array $b) => $a['line'] <=> $b['line']);
        $lines = [];

        foreach ($corrections as $index => $correction) {
            $original = $invoiceLines[$correction['line']] ?? null;
            if ($original === null || ($index > 0 && $corrections[$index - 1]['line'] === $correction['line'])) {
                throw new Rejection('invalid_correction', 'Každá opravená položka musí být na faktuře a v dobropisu jen jednou.', ['line' => $correction['line']]);
            }
            $lines[] = [
                'name' => $original['name'],
                ...self::credited($correction, $original['quantity'], $original['unit_price'], $original['unit'], $invoiceAmounts[$correction['line'] - 1]['amount']),
                'vat_code' => $original['vat_code'],
                'vat_mode' => $original['vat_mode'],
                'vat_rate_bp' => $original['vat_rate_bp'],
                'origin' => $original['origin'],
                'price_list_item_id' => $original['price_list_item_id'],
            ];
        }
        $method = PaymentMethod::from($invoice->payment_method);
        $invoiceDay = LocalDate::fromString($invoice->taxable_date);
        $totals = DocumentTotals::compute(
            array_map(fn (array $line) => new LineItem($line['quantity'], $line['unit_price'], $line['vat_mode'], $line['vat_code']), $lines),
            $invoice->price_basis,
            $invoiceDay,
            $method,
            self::sealedRates($lines, $invoiceDay),
        );
        /** @var array{number: string, iban: string}|null $account */
        $account = $invoice->supplier_snapshot['bank_account'] ?? null;

        return new DocumentContent($lines, $totals, $invoice->price_basis, $taxableDate, new PaymentTerms($method, $dueDays, $account));
    }

    /**
     * Sazby zapečetěné na položkách faktury, platné jen v její den plnění: dobropis vrací daň v sazbě, kterou faktura
     * účtovala, i kdyby se tabulka sazeb později změnila.
     *
     * @param  list<ContentLine>  $lines
     */
    private static function sealedRates(array $lines, LocalDate $invoiceDay): VatRateSchedule
    {
        $rates = [];
        foreach ($lines as $line) {
            if ($line['vat_code'] !== null) {
                $rates[] = ['code' => $line['vat_code'], 'rate_bp' => $line['vat_rate_bp'], 'valid_from' => (string) $invoiceDay, 'valid_until' => (string) $invoiceDay->next()];
            }
        }

        return new VatRateSchedule($rates);
    }

    /**
     * Množství, jednotka a cena položky dobropisu. Množství opraví nejvýš množství faktury za její cenu; částka nejvýš
     * částku položky faktury, jako paušál s množstvím −1.
     *
     * @param  Correction  $correction
     * @param  numeric-string  $quantity  množství položky faktury
     * @return array{quantity: string, unit: string, unit_price: int}
     *
     * @throws Rejection `invalid_correction`, `correction_exceeds_line`
     */
    private static function credited(array $correction, string $quantity, int $unitPrice, string $unit, int $invoiceAmount): array
    {
        $byQuantity = $correction['quantity'] !== null;
        if ($byQuantity === ($correction['amount'] !== null)) {
            throw new Rejection('invalid_correction', 'Oprava položky je buď množství, nebo částka.', ['line' => $correction['line']]);
        }
        if ($byQuantity) {
            $credited = (string) $correction['quantity'];
            // Tvar sloupce `numeric(12,3)` bez znaménka; `is_numeric` jen zúží typ pro `bccomp`.
            if (preg_match('/\A\d{1,9}(\.\d{1,3})?\z/', $credited) !== 1 || ! is_numeric($credited) || bccomp($credited, '0', 3) <= 0) {
                throw new Rejection('invalid_correction', 'Opravené množství musí být kladné číslo.', ['line' => $correction['line']]);
            }
            if (bccomp($credited, $quantity, 3) > 0) {
                throw new Rejection('correction_exceeds_line', 'Dobropis nemůže opravit víc, než je na položce faktury.', ['line' => $correction['line']]);
            }

            return ['quantity' => bcmul($credited, '-1', 3), 'unit' => $unit, 'unit_price' => $unitPrice];
        }
        $amount = (int) $correction['amount'];
        if ($amount <= 0) {
            throw new Rejection('invalid_correction', 'Opravená částka musí být kladná.', ['line' => $correction['line']]);
        }
        if ($amount > $invoiceAmount) {
            throw new Rejection('correction_exceeds_line', 'Dobropis nemůže opravit víc, než je na položce faktury.', ['line' => $correction['line']]);
        }

        return ['quantity' => '-1.000', 'unit' => Unit::LumpSum->value, 'unit_price' => $amount];
    }
}
