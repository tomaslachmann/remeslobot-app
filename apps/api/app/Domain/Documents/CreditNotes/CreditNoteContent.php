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
 * ({@see DocumentTotals::correction()}): dobropisy po částech dají dohromady přesně celou fakturu. Stejně se počítá
 * částka opravy množstvím na položce: rozdíl částky položky po opravě a před ní, takže dělení množství nenechá ani
 * nepřetáhne haléř. Strop se hlídá po položkách napříč všemi dobropisy faktury: množství ani částka položky nesmí
 * jít pod nulu.
 *
 * Faktura se slevou (#2563) má řádky slev se zápornou částkou. Oprava takového řádku je zrcadlo: jeho částku posouvá
 * k nule (položka dobropisu je kladná) a přes nulu nesmí. Dobropis celé faktury tak opraví položky i řádky slev a je
 * jejím přesným zrcadlem po řádcích i po sazbách. Aby dobropis nevrátil víc, než zákazník po slevě zaplatil, nesmí
 * po opravách žádná skupina rekapitulace faktury (režim a sazba) zůstat záporná: kdo vrací všechny položky skupiny,
 * musí vrátit i její slevu.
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
 * @phpstan-type LineState array{quantity: numeric-string, lumps: int}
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
        [$invoiceLines, $before, $state] = self::history($invoice);
        usort($corrections, fn (array $a, array $b) => $a['line'] <=> $b['line']);
        $lines = [];
        $items = [];

        foreach ($corrections as $index => $correction) {
            $original = $invoiceLines[$correction['line']] ?? null;
            if ($original === null || ($index > 0 && $corrections[$index - 1]['line'] === $correction['line'])) {
                throw new Rejection('invalid_correction', 'Každá opravená položka musí být na faktuře a v dobropisu jen jednou.', ['line' => $correction['line']]);
            }
            [$quantity, $unit, $unitPrice] = self::credited($correction, $original);
            [$item, $after] = self::applied($original, $state[$original['id']], [$quantity, $unit, $unitPrice]);
            // Oprava jde proti řádku faktury: položku snižuje (dobropis je záporný), řádek slevy vrací k nule. Oprava, která
            // částku řádku tím směrem neposune (nulová cena nebo cena s opačným znaménkem, nebo tak malé množství, že se
            // částka zbylého množství nezmění), se odmítne.
            if (($item->amount() <=> 0) !== -self::sign($original)) {
                throw new Rejection('invalid_correction', 'Oprava musí částku položky snížit.', ['line' => $correction['line']]);
            }
            $items[] = $item;
            $state[$original['id']] = $after;
            self::assertWithinLine($correction['line'], $original, $after);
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
        self::assertGroupsNotNegative($invoiceLines, $state);
        self::assertLowersInvoice(array_column($lines, 'vat_rate_bp'), $items);
        $method = PaymentMethod::from($invoice->payment_method);
        $invoiceDay = LocalDate::fromString($invoice->taxable_date);
        $totals = DocumentTotals::correction(
            $before,
            $items,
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
     * Co z položek faktury zbývá po vystavených dobropisech, podle pořadí položky: zbylé množství a částka položky
     * (zbylé množství za cenu položky plus opravy částkou). Týž stav, ze kterého {@see of()} hlídá strop položky.
     *
     * @return array<int, array{quantity: numeric-string, amount: int}>
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public static function remaining(Document $invoice): array
    {
        [$invoiceLines, , $state] = self::history($invoice);

        return array_map(fn (array $line): array => [
            'quantity' => $state[$line['id']]['quantity'],
            'amount' => self::lineAmount($line, $state[$line['id']]),
        ], $invoiceLines);
    }

    /**
     * Položky faktury podle pořadí, položky faktury a dřívějších dobropisů pro součty „před“ a stav každé položky
     * po vystavených dobropisech.
     *
     * @return array{array<int, InvoiceLine>, list<LineItem>, array<string, LineState>}
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function history(Document $invoice): array
    {
        /** @var array<int, InvoiceLine> $invoiceLines */
        $invoiceLines = DB::table('document_lines')->where('document_id', $invoice->id)->orderBy('position')
            ->get(['id', 'position', 'name', 'quantity', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id'])
            ->keyBy('position')->map(fn (object $line) => (array) $line)->all();
        $byId = array_column($invoiceLines, null, 'id');
        $before = array_map(fn (array $line) => self::item($line, $line['quantity'], $line['unit_price']), array_values($invoiceLines));
        /** @var array<string, LineState> $state */
        $state = array_map(fn (array $line) => ['quantity' => $line['quantity'], 'lumps' => 0], $byId);
        foreach (InvoiceCredits::lines($invoice) as $credited) {
            $id = $credited['corrected_line_id'];
            $corrected = $byId[$id] ?? throw new LogicException('Položka dobropisu neodkazuje na položku faktury.');
            [$before[], $state[$id]] = self::applied($corrected, $state[$id], [$credited['quantity'], $credited['unit'], $credited['unit_price']]);
        }

        return [$invoiceLines, $before, $state];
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

    /** @param  InvoiceLine  $line */
    private static function item(array $line, string $quantity, int $unitPrice, ?int $differenceAmount = null): LineItem
    {
        return new LineItem($quantity, $unitPrice, $line['vat_mode'], $line['vat_code'], $differenceAmount);
    }

    /**
     * Oprava položky faktury a stav položky po ní. Oprava množstvím (v jednotce a ceně položky) má částku jako rozdíl
     * částky zbylého množství po opravě a před ní; oprava částkou je paušál a sčítá se zvlášť.
     *
     * @param  InvoiceLine  $original
     * @param  LineState  $state  zbylé množství položky a součet oprav částkou před touto opravou
     * @param  array{numeric-string, string, int}  $credit  `[množství, jednotka, cena]` položky dobropisu
     * @return array{LineItem, LineState}
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function applied(array $original, array $state, array $credit): array
    {
        [$quantity, $unit, $unitPrice] = $credit;
        if ($unit !== $original['unit'] || $unitPrice !== $original['unit_price']) {
            $item = self::item($original, $quantity, $unitPrice);

            return [$item, ['quantity' => $state['quantity'], 'lumps' => ExactAmount::sum([$state['lumps'], $item->amount()])]];
        }
        $remaining = bcadd($state['quantity'], $quantity, 3);
        $difference = ExactAmount::subtract(self::item($original, $remaining, $unitPrice)->amount(), self::item($original, $state['quantity'], $unitPrice)->amount());

        return [self::item($original, $quantity, $unitPrice, $difference), ['quantity' => $remaining, 'lumps' => $state['lumps']]];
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

        return $line;
    }

    /**
     * Znaménko řádku faktury: položka je kladná (i nulová se opravuje jako položka), řádek slevy záporný.
     *
     * @param  InvoiceLine  $original
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function sign(array $original): int
    {
        return self::item($original, $original['quantity'], $original['unit_price'])->amount() < 0 ? -1 : 1;
    }

    /**
     * Po všech opravách nesmí žádná skupina rekapitulace faktury (režim, kód a sazba DPH) zůstat záporná: to by dobropisy
     * vrátily víc, než zákazník za tu část faktury po slevě zaplatil (#2563). Faktura bez řádků slev to splní vždy.
     *
     * @param  array<int, InvoiceLine>  $invoiceLines
     * @param  array<string, LineState>  $state  stav řádků po všech opravách včetně nových
     *
     * @throws Rejection `credit_exceeds_invoice`
     */
    private static function assertGroupsNotNegative(array $invoiceLines, array $state): void
    {
        $groups = [];
        foreach ($invoiceLines as $line) {
            $groups["{$line['vat_mode']}|{$line['vat_code']}|{$line['vat_rate_bp']}"][] = self::lineAmount($line, $state[$line['id']]);
        }
        if (array_any($groups, fn (array $amounts): bool => ExactAmount::sum($amounts) < 0)) {
            throw new Rejection('credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.');
        }
    }

    /**
     * Dobropis fakturu snižuje: opravy žádné skupiny rekapitulace (režim, kód a sazba DPH) nesmí dát dohromady kladnou
     * částku. Řádek slevy tak jde vrátit jen spolu s položkami, ze kterých slevu dával (#2563).
     *
     * @param  list<int>  $rates  sazba DPH opravované položky faktury ke každé položce dobropisu
     * @param  list<LineItem>  $items  položky dobropisu
     *
     * @throws Rejection `invalid_correction`
     */
    private static function assertLowersInvoice(array $rates, array $items): void
    {
        // Položky dobropisu jsou v pořadí položek faktury, které opravují; skupina je táž jako v rekapitulaci faktury.
        $groups = [];
        foreach ($items as $index => $item) {
            $groups["{$item->vatMode}|{$item->vatCode}|{$rates[$index]}"][] = $item->amount();
        }
        if (array_any($groups, fn (array $amounts): bool => ExactAmount::sum($amounts) > 0)) {
            throw new Rejection('invalid_correction', 'Dobropis musí částku faktury snížit.');
        }
    }

    /**
     * Strop řádku napříč dobropisy: po všech opravách nesmí zbylé množství jít pod nulu a částka řádku (zbylé
     * množství za cenu položky plus opravy částkou) nesmí přejít přes nulu: u položky pod ni, u řádku slevy nad ni.
     *
     * @param  InvoiceLine  $original
     * @param  LineState  $after  stav položky po všech opravách včetně nové
     *
     * @throws Rejection `credit_exceeds_invoice`
     */
    private static function assertWithinLine(int $position, array $original, array $after): void
    {
        $amount = self::lineAmount($original, $after);
        if (($amount <=> 0) === -self::sign($original) || bccomp($after['quantity'], '0', 3) < 0) {
            throw new Rejection('credit_exceeds_invoice', 'Dobropis by spolu s dřívějšími opravil víc, než je na položce faktury.', ['line' => $position]);
        }
    }

    /**
     * Částka položky ve stavu `$state`: zbylé množství za cenu položky plus opravy částkou.
     *
     * @param  InvoiceLine  $original
     * @param  LineState  $state
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function lineAmount(array $original, array $state): int
    {
        return ExactAmount::sum([self::item($original, $state['quantity'], $original['unit_price'])->amount(), $state['lumps']]);
    }
}
