<?php

namespace App\Domain\Documents\CreditNotes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Units\Unit;
use App\Support\Text\Blank;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Obsah dobropisu (CONTEXT: Dobropis; #54): zrcadlo položek vystavené faktury, které se opravují, se zápornými
 * částkami. Oprava položky je buď množství (`quantity`: „o hodinu víc“ = 1 hodina té položky za její cenu), nebo
 * částka (`amount`: sleva z položky jako paušál). Položka dobropisu nese název, režim, kód a sazbu DPH opravované
 * položky a odkaz na ni (`corrected_line_id`).
 *
 * Součty jsou rozdíl faktury po opravě a před ní, kde „před“ obsahuje i dřívější dobropisy
 * ({@see DocumentTotals::correction()}): dobropisy po částech dají dohromady přesně celou fakturu. Strop se hlídá po
 * položkách napříč všemi dobropisy faktury: množství ani částka položky nesmí jít pod nulu.
 *
 * Sazba je ta, kterou položka faktury zapečetila ke dni plnění faktury (§ 42 odst. 7 písm. a ZDPH), ne sazba ke
 * dni dobropisu; dobropis sám má den plnění `$taxableDate` (den opravy). Základ ceny je faktury. Způsob platby
 * a účet dodavatele jsou faktury, lhůta je vstup.
 *
 * Důvod opravy (§ 45 odst. 1 písm. e ZDPH) je povinný text řemeslníka. Kód ho nevykládá, jen ořízne bílé znaky na
 * okrajích ({@see Blank}) a omezí délku; zapečetí se s dokladem.
 *
 * @phpstan-import-type ContentLine from DocumentContent
 *
 * @phpstan-type Correction array{line: int, quantity: string|null, amount: int|null}
 * @phpstan-type InvoiceLine array{id: string, name: string, quantity: numeric-string, unit: string, unit_price: int, vat_code: string|null, vat_mode: string, vat_rate_bp: int, origin: string, price_list_item_id: string|null}
 */
final class CreditNoteContent
{
    /**
     * @param  Document  $invoice  vystavená faktura, kterou dobropis opravuje
     * @param  list<Correction>  $corrections  `line` je pořadí položky na faktuře (od 1); vyplněné je právě jedno z `quantity` a `amount`
     * @param  string  $reason  důvod opravy, jak ho řemeslník zadal
     *
     * @throws Rejection `missing_correction_reason`, `correction_reason_too_long`, `invalid_correction`, `credit_exceeds_invoice`, `invalid_due_term`
     */
    public static function of(Document $invoice, array $corrections, string $reason, int $dueDays, LocalDate $taxableDate): DocumentContent
    {
        if ($invoice->state !== Document::ISSUED || $invoice->taxable_date === null || $invoice->payment_method === null || $invoice->price_basis === null) {
            throw new LogicException('Dobropis opravuje jen vystavenou fakturu.');
        }
        $reason = self::reason($reason);
        if ($corrections === []) {
            throw new Rejection('invalid_correction', 'Dobropis potřebuje aspoň jednu opravenou položku.');
        }
        /** @var array<int, InvoiceLine> $invoiceLines */
        $invoiceLines = DB::table('document_lines')->where('document_id', $invoice->id)->orderBy('position')
            ->get(['id', 'position', 'name', 'quantity', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id'])
            ->keyBy('position')->map(fn (object $line) => (array) $line)->all();
        $byId = array_column($invoiceLines, null, 'id');
        $before = array_map(fn (array $line) => self::item($line, $line['quantity'], $line['unit_price']), array_values($invoiceLines));
        $earlier = [];
        foreach (InvoiceCredits::lines($invoice) as $credited) {
            $corrected = $byId[$credited['corrected_line_id']] ?? throw new LogicException('Položka dobropisu neodkazuje na položku faktury.');
            $before[] = self::item($corrected, $credited['quantity'], $credited['unit_price']);
            $earlier[$credited['corrected_line_id']][] = [$credited['quantity'], $credited['unit'], $credited['unit_price']];
        }
        usort($corrections, fn (array $a, array $b) => $a['line'] <=> $b['line']);
        $lines = [];

        foreach ($corrections as $index => $correction) {
            $original = $invoiceLines[$correction['line']] ?? null;
            if ($original === null || ($index > 0 && $corrections[$index - 1]['line'] === $correction['line'])) {
                throw new Rejection('invalid_correction', 'Každá opravená položka musí být na faktuře a v dobropisu jen jednou.', ['line' => $correction['line']]);
            }
            [$quantity, $unit, $unitPrice] = self::credited($correction, $original);
            self::assertWithinLine($correction['line'], $original, [...$earlier[$original['id']] ?? [], [$quantity, $unit, $unitPrice]]);
            $lines[] = [
                'name' => $original['name'],
                'quantity' => $quantity,
                'unit' => $unit,
                'unit_price' => $unitPrice,
                'vat_code' => $original['vat_code'],
                'vat_mode' => $original['vat_mode'],
                'vat_rate_bp' => $original['vat_rate_bp'],
                'origin' => $original['origin'],
                'price_list_item_id' => $original['price_list_item_id'],
                'corrected_line_id' => $original['id'],
            ];
        }
        $method = PaymentMethod::from($invoice->payment_method);
        $invoiceDay = LocalDate::fromString($invoice->taxable_date);
        $totals = DocumentTotals::correction(
            $before,
            array_map(fn (array $line) => new LineItem($line['quantity'], $line['unit_price'], $line['vat_mode'], $line['vat_code']), $lines),
            $invoice->price_basis,
            $invoiceDay,
            $method,
            self::sealedRates(array_values($invoiceLines), $invoiceDay),
        );
        /** @var array{number: string, iban: string}|null $account */
        $account = $invoice->supplier_snapshot['bank_account'] ?? null;

        return new DocumentContent($lines, $totals, $invoice->price_basis, $taxableDate, new PaymentTerms($method, $dueDays, $account), $reason);
    }

    /**
     * Důvod opravy bez bílých znaků na okrajích.
     *
     * @throws Rejection `missing_correction_reason`, `correction_reason_too_long`
     */
    private static function reason(string $reason): string
    {
        $trimmed = Blank::trim($reason) ?? throw new Rejection('missing_correction_reason', 'Dobropis potřebuje důvod opravy.');
        if (mb_strlen($trimmed) > DocumentContent::REASON_LIMIT) {
            throw new Rejection('correction_reason_too_long', 'Důvod opravy je moc dlouhý.', ['limit' => DocumentContent::REASON_LIMIT]);
        }

        return $trimmed;
    }

    /** @param  InvoiceLine  $line */
    private static function item(array $line, string $quantity, int $unitPrice): LineItem
    {
        return new LineItem($quantity, $unitPrice, $line['vat_mode'], $line['vat_code']);
    }

    /**
     * Sazby zapečetěné na položkách faktury, platné jen v její den plnění: dobropis vrací daň v sazbě, kterou faktura
     * účtovala, i kdyby se tabulka sazeb později změnila.
     *
     * @param  list<InvoiceLine>  $lines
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
     * Množství, jednotka a cena položky dobropisu: množství položky faktury za její cenu, nebo částka jako paušál −1.
     * Oprava musí částku položky snížit; nulová nebo kladná oprava (položka s nulovou nebo zápornou cenou) se odmítne.
     *
     * @param  Correction  $correction
     * @param  InvoiceLine  $original
     * @return array{numeric-string, string, int}
     *
     * @throws Rejection `invalid_correction`
     */
    private static function credited(array $correction, array $original): array
    {
        $byQuantity = $correction['quantity'] !== null;
        if ($byQuantity === ($correction['amount'] !== null)) {
            throw new Rejection('invalid_correction', 'Oprava položky je buď množství, nebo částka.', ['line' => $correction['line']]);
        }
        $line = ['-1.000', Unit::LumpSum->value, (int) $correction['amount']];
        if ($byQuantity) {
            $credited = (string) $correction['quantity'];
            // Tvar sloupce `numeric(12,3)` bez znaménka; `is_numeric` jen zúží typ pro `bccomp`.
            if (preg_match('/\A\d{1,9}(\.\d{1,3})?\z/', $credited) !== 1 || ! is_numeric($credited) || bccomp($credited, '0', 3) <= 0) {
                throw new Rejection('invalid_correction', 'Opravené množství musí být kladné číslo.', ['line' => $correction['line']]);
            }
            $line = [bcmul($credited, '-1', 3), $original['unit'], $original['unit_price']];
        }
        if (self::item($original, $line[0], $line[2])->amount() >= 0) {
            throw new Rejection('invalid_correction', 'Oprava musí částku položky snížit.', ['line' => $correction['line']]);
        }

        return $line;
    }

    /**
     * Strop položky napříč dobropisy: po všech opravách nesmí jít pod nulu částka položky ani množství opravené
     * množstvím (oprava v jednotce a ceně položky).
     *
     * @param  InvoiceLine  $original
     * @param  list<array{numeric-string, string, int}>  $credits  dřívější opravy položky a nová, `[množství, jednotka, cena]`
     *
     * @throws Rejection `credit_exceeds_invoice`
     */
    private static function assertWithinLine(int $position, array $original, array $credits): void
    {
        $amount = self::item($original, $original['quantity'], $original['unit_price'])->amount();
        $quantity = $original['quantity'];
        foreach ($credits as [$creditQuantity, $unit, $unitPrice]) {
            $amount = ExactAmount::sum([$amount, self::item($original, $creditQuantity, $unitPrice)->amount()]);
            if ($unit === $original['unit'] && $unitPrice === $original['unit_price']) {
                $quantity = bcadd($quantity, $creditQuantity, 3);
            }
        }
        if ($amount < 0 || bccomp($quantity, '0', 3) < 0) {
            throw new Rejection('credit_exceeds_invoice', 'Dobropis by spolu s dřívějšími opravil víc, než je na položce faktury.', ['line' => $position]);
        }
    }
}
