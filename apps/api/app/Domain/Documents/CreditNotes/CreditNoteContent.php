<?php

namespace App\Domain\Documents\CreditNotes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\Remaining\RemainingInvoice;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Units\Unit;
use App\Support\Text\Blank;
use App\Support\Time\LocalDate;
use LogicException;

/**
 * Obsah dobropisu (CONTEXT: Dobropis; #54): zrcadlo položek vystavené faktury, které se opravují, se zápornými
 * částkami. Oprava položky je buď množství (`quantity`: „o hodinu víc“ = 1 hodina té položky za její cenu), nebo
 * částka (`amount`: kolik se z položky vrací, jako paušál). Položka dobropisu nese název, režim, kód a sazbu DPH opravované
 * položky a odkaz na ni (`corrected_line_id`).
 *
 * Součty jsou rozdíl faktury po opravě a před ní, kde „před“ obsahuje i dřívější dobropisy
 * ({@see DocumentTotals::correction()}): dobropisy po částech dají dohromady přesně celou fakturu. Stejně se počítá
 * částka opravy množstvím na položce: rozdíl částky položky po opravě a před ní, takže dělení množství nenechá ani
 * nepřetáhne haléř. Strop se hlídá po položkách napříč všemi dobropisy faktury: množství ani částka položky nesmí
 * jít pod nulu.
 *
 * Faktura se slevou (#2563) má řádky slev se zápornou částkou. Opravují se jen položky; s vrácenou částí položky se vrátí
 * poměrně i sleva (zakladatel 28. 12. 2026: „Vracet poměrně se slevou“) a počítá ji kód ({@see RemainingInvoice}).
 * Dobropisy proto nevrátí víc, než zákazník po slevě zaplatil, a dobropis celé faktury je její přesné zrcadlo po řádcích
 * i po sazbách. Oprava samotného řádku slevy by fakturu zdražila, odmítne se.
 *
 * Řečená částka (`amount`) je to, co zákazník dostane zpět, tedy po slevě a s DPH, i když má faktura ceny bez DPH; základ
 * daně to je, jen když to řemeslník výslovně řekl (`amount_vat` `without_vat`; zakladatel 31. 12. 2026: „500 Kč včetně DPH“).
 *
 * Sazba je ta, kterou položka faktury zapečetila ke dni plnění faktury (§ 42 odst. 7 písm. a ZDPH), ne sazba ke
 * dni dobropisu; dobropis sám má den plnění `$taxableDate` (den opravy). Základ ceny je faktury. Způsob platby
 * a účet dodavatele jsou faktury, lhůta je vstup.
 *
 * Důvod opravy (§ 45 odst. 1 písm. e ZDPH) je povinný text řemeslníka. Kód ho nevykládá, jen ořízne bílé znaky na
 * okrajích ({@see Blank}) a omezí délku; zapečetí se s dokladem.
 *
 * @phpstan-import-type ContentLine from DocumentContent
 * @phpstan-import-type InvoiceLine from RemainingInvoice
 *
 * @phpstan-type Correction array{line: int, quantity: string|null, amount: int|null, amount_vat?: string|null}
 */
final class CreditNoteContent
{
    /** Dobropis, který nic nevrací: oprava samotné slevy, nebo položek, které po slevě nic nestály. */
    private const string NOT_LOWER = 'Dobropis musí částku faktury snížit.';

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
        $before = RemainingInvoice::of($invoice);
        usort($corrections, fn (array $a, array $b) => $a['line'] <=> $b['line']);
        $after = $before;
        $credits = [];

        foreach ($corrections as $index => $correction) {
            $line = $correction['line'];
            if (! isset($before->lines[$line]) || ($index > 0 && $corrections[$index - 1]['line'] === $line)) {
                throw new Rejection('invalid_correction', 'Každá opravená položka musí být na faktuře a v dobropisu jen jednou.', ['line' => $line]);
            }
            if ($before->isDiscount($line)) {
                throw new Rejection('invalid_correction', self::NOT_LOWER, ['line' => $line]);
            }
            [$credit, $after] = self::credit($correction, $after);
            [$item, $after] = $after->credited($line, $credit);
            // Dobropis musí být záporný: oprava, která částku položky nesníží (nulová nebo záporná cena, nebo tak malé
            // množství, že se částka zbylého množství nezmění), se odmítne.
            if ($item->amount() >= 0) {
                throw new Rejection('invalid_correction', 'Oprava musí částku položky snížit.', ['line' => $line]);
            }
            // Strop položky napříč dobropisy: pod nulu nesmí zbylé množství ani částka.
            if ($after->amount($line) < 0 || bccomp($after->quantity($line), '0', 3) < 0) {
                throw self::overLine($line);
            }
            $credits[$line] = [$item, $credit];
        }
        $credits += $after->discountShares();
        ksort($credits);
        $lines = [];
        foreach ($credits as $position => [, [$quantity, $unit, $unitPrice]]) {
            $original = $before->lines[$position];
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
            $before->items,
            array_column($credits, 0),
            $invoice->price_basis,
            $invoiceDay,
            $method,
            self::sealedRates(array_values($before->lines), $invoiceDay),
            $before->vatDrifts(),
            $after->vatDrifts(),
        );
        // Se slevou 100 % vrácená položka nic nevrací. Fakturu, která je celá za nulu, stornovat jde.
        if ($totals->total >= 0 && ($invoice->totals['total'] ?? 0) !== 0) {
            throw new Rejection('invalid_correction', self::NOT_LOWER);
        }
        /** @var array{number: string, iban: string}|null $account */
        $account = $invoice->supplier_snapshot['bank_account'] ?? null;

        return new DocumentContent($lines, $totals, $invoice->price_basis, $taxableDate, new PaymentTerms($method, $dueDays, $account), $reason);
    }

    /**
     * Co z položek faktury zbývá po vystavených dobropisech, podle pořadí položky: zbylé množství a částka položky
     * (zbylé množství za cenu položky plus opravy částkou). Týž stav, ze kterého {@see of()} hlídá strop položky.
     * `returnable` je, kolik peněz za ni jde nejvýš vrátit řečenou částkou: po slevě a s DPH.
     *
     * @return array<int, array{quantity: numeric-string, amount: int, returnable: int}>
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public static function remaining(Document $invoice): array
    {
        $remaining = RemainingInvoice::of($invoice);
        $positions = array_keys($remaining->lines);

        return array_combine($positions, array_map(fn (int $position): array => [
            'quantity' => $remaining->quantity($position),
            'amount' => $remaining->amount($position),
            'returnable' => $remaining->isDiscount($position) ? 0 : $remaining->returnable($position),
        ], $positions));
    }

    /**
     * Důvod opravy bez bílých znaků na okrajích.
     *
     * @throws Rejection `missing_correction_reason`, `correction_reason_too_long`
     */
    private static function reason(string $reason): string
    {
        $trimmed = Blank::trimToNull($reason) ?? throw new Rejection('missing_correction_reason', 'Dobropis potřebuje důvod opravy.');
        if (mb_strlen($trimmed) > DocumentContent::REASON_LIMIT) {
            throw new Rejection('correction_reason_too_long', 'Důvod opravy je moc dlouhý.', ['limit' => DocumentContent::REASON_LIMIT]);
        }

        return $trimmed;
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
     * Množství, jednotka a cena položky dobropisu: množství položky faktury za její cenu, nebo paušál −1 za cenu, se kterou
     * se vrátí přesně řečená částka ({@see RemainingInvoice::forSaid()}); a stav faktury, ze kterého se počítá.
     *
     * @param  Correction  $correction
     * @return array{array{numeric-string, string, int}, RemainingInvoice}
     *
     * @throws Rejection `invalid_correction`, `credit_exceeds_invoice`
     */
    private static function credit(array $correction, RemainingInvoice $remaining): array
    {
        ['line' => $line, 'quantity' => $quantity, 'amount' => $amount] = $correction;
        if (($quantity !== null) === ($amount !== null)) {
            throw new Rejection('invalid_correction', 'Oprava položky je buď množství, nebo částka.', ['line' => $line]);
        }
        if ($quantity !== null) {
            // Tvar sloupce `numeric(12,3)` bez znaménka; `is_numeric` jen zúží typ pro `bccomp`.
            if (preg_match('/\A\d{1,9}(\.\d{1,3})?\z/', $quantity) !== 1 || ! is_numeric($quantity) || bccomp($quantity, '0', 3) <= 0) {
                throw new Rejection('invalid_correction', 'Opravené množství musí být kladné číslo.', ['line' => $line]);
            }

            return [[bcmul($quantity, '-1', 3), $remaining->lines[$line]['unit'], $remaining->lines[$line]['unit_price']], $remaining];
        }
        if ($amount < 1) {
            throw new Rejection('invalid_correction', 'Oprava musí částku položky snížit.', ['line' => $line]);
        }
        $withoutVat = ($correction['amount_vat'] ?? null) === Discount::WITHOUT_VAT;
        if ($amount > $remaining->returnable($line, $withoutVat)) {
            throw $remaining->discounts($line)
                ? new Rejection('credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.', ['line' => $line])
                : self::overLine($line);
        }
        [$price, $remaining] = $remaining->forSaid($line, $amount, $withoutVat);

        return [['-1.000', Unit::LumpSum->value, $price], $remaining];
    }

    private static function overLine(int $line): Rejection
    {
        return new Rejection('credit_exceeds_invoice', 'Dobropis by spolu s dřívějšími opravil víc, než je na položce faktury.', ['line' => $line]);
    }
}
