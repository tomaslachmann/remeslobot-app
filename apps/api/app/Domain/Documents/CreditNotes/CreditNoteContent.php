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
use App\Domain\Quotes\Content\QuoteLine;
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
 * Faktura se slevou (#2563) má řádky slev se zápornou částkou. Opravují se jen položky; s vrácenou částí položky se vrátí
 * poměrně i sleva (zakladatel 28. 12. 2026: „Vracet poměrně se slevou“) a počítá ji tady kód ({@see self::discountShares()}).
 * Řečená částka je konečná: vrátí se přesně ona a cena před slevou se k ní dopočítá ({@see self::beforeDiscounts()}).
 * Dobropisy proto nevrátí víc, než zákazník po slevě zaplatil, a dobropis celé faktury je její přesné zrcadlo po řádcích
 * i po sazbách. Oprava samotného řádku slevy by fakturu zdražila, odmítne se.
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
 * @phpstan-type InvoiceLine array{id: string, name: string, quantity: numeric-string, unit: string, unit_price: int, vat_code: string|null, vat_mode: string, vat_rate_bp: int, origin: string, price_list_item_id: string|null, line_key: int|null, discounted_line_key: int|null}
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
        [$invoiceLines, $before, $state] = self::history($invoice);
        usort($corrections, fn (array $a, array $b) => $a['line'] <=> $b['line']);
        $after = $state;
        $credits = [];

        foreach ($corrections as $index => $correction) {
            $original = $invoiceLines[$correction['line']] ?? null;
            if ($original === null || ($index > 0 && $corrections[$index - 1]['line'] === $correction['line'])) {
                throw new Rejection('invalid_correction', 'Každá opravená položka musí být na faktuře a v dobropisu jen jednou.', ['line' => $correction['line']]);
            }
            if (self::isDiscount($original)) {
                throw new Rejection('invalid_correction', self::NOT_LOWER, ['line' => $correction['line']]);
            }
            $credit = self::credited($correction, $original);
            if ($correction['amount'] !== null) {
                $credit[2] = self::beforeDiscounts($invoiceLines, $after, $correction['line'], $credit[2]);
            }
            [$item, $after[$original['id']]] = self::applied($original, $state[$original['id']], $credit);
            // Dobropis musí být záporný: oprava, která částku položky nesníží (nulová nebo záporná cena, nebo tak malé
            // množství, že se částka zbylého množství nezmění), se odmítne.
            if ($item->amount() >= 0) {
                throw new Rejection('invalid_correction', 'Oprava musí částku položky snížit.', ['line' => $correction['line']]);
            }
            self::assertWithinLine($correction['line'], $original, $after[$original['id']]);
            $credits[$correction['line']] = [$item, $credit];
        }
        $credits += self::discountShares($invoiceLines, $after);
        ksort($credits);
        $lines = [];
        foreach ($credits as $position => [, [$quantity, $unit, $unitPrice]]) {
            $original = $invoiceLines[$position];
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
            array_column($credits, 0),
            $invoice->price_basis,
            $invoiceDay,
            $method,
            self::sealedRates(array_values($invoiceLines), $invoiceDay),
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
     * `returnable` je, kolik z ní jde nejvýš vrátit částkou: totéž po slevě, bez slev stejné jako `amount`.
     *
     * @return array<int, array{quantity: numeric-string, amount: int, returnable: int}>
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public static function remaining(Document $invoice): array
    {
        [$invoiceLines, , $state] = self::history($invoice);

        $remaining = [];
        foreach ($invoiceLines as $position => $line) {
            $amount = self::lineAmount($line, $state[$line['id']]);
            $remaining[$position] = [
                'quantity' => $state[$line['id']]['quantity'],
                'amount' => $amount,
                'returnable' => self::isDiscount($line) ? 0 : self::returned($invoiceLines, $state, $position, $amount),
            ];
        }

        return $remaining;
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
            ->get(['id', 'position', 'name', 'quantity', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id', 'line_key', 'discounted_line_key'])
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
     * Opravy řádků slev k opravám položek: o kolik se řádek slevy liší od svého dílu ze zbylé ceny ({@see self::settled()}).
     *
     * @param  array<int, InvoiceLine>  $invoiceLines
     * @param  array<string, LineState>  $state  stav řádků po opravách položek
     * @return array<int, array{LineItem, array{numeric-string, string, int}}> položka výpočtu a `[množství, jednotka, cena]` řádku dobropisu podle pořadí řádku slevy
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function discountShares(array $invoiceLines, array $state): array
    {
        $settled = self::settled($invoiceLines, $state);
        $shares = [];
        foreach (array_filter($invoiceLines, self::isDiscount(...)) as $position => $discount) {
            $share = ExactAmount::subtract(self::lineAmount($discount, $state[$discount['id']]), self::lineAmount($discount, $settled[$discount['id']]));
            if ($share !== 0) {
                $credit = ['-1.000', Unit::LumpSum->value, $share];
                $shares[$position] = [self::applied($discount, $state[$discount['id']], $credit)[0], $credit];
            }
        }

        return $shares;
    }

    /**
     * Stav, ve kterém má každý řádek slevy svůj díl ze zbylé ceny: klesne ve stejném poměru jako cena, ze které se odečetl,
     * tedy řádky faktury od jeho položky (u slevy z celé nabídky od první) po něj, ve stejné skupině rekapitulace. Poměr se
     * bere z celé faktury, ne z posledního dobropisu, takže na pořadí ani počtu dobropisů nezáleží a s poslední vrácenou
     * položkou je sleva přesně na nule.
     *
     * @param  array<int, InvoiceLine>  $invoiceLines
     * @param  array<string, LineState>  $state
     * @return array<string, LineState>
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function settled(array $invoiceLines, array $state): array
    {
        foreach (array_filter($invoiceLines, self::isDiscount(...)) as $position => $discount) {
            $id = $discount['id'];
            $key = $discount['discounted_line_key'];
            $from = $key === null ? 1 : (int) array_find_key($invoiceLines, fn (array $line): bool => $line['line_key'] === $key);
            $priced = array_filter($invoiceLines, fn (array $line, int $at): bool => $at >= $from && $at < $position && self::group($line) === self::group($discount), ARRAY_FILTER_USE_BOTH);
            $whole = ExactAmount::sum(array_values(array_map(self::original(...), $priced)));
            $left = self::total($priced, $state);
            $over = ExactAmount::subtract(self::lineAmount($discount, $state[$id]), ExactAmount::mulDiv(self::original($discount), $left, $whole));
            $state[$id] = ['quantity' => $state[$id]['quantity'], 'lumps' => ExactAmount::subtract($state[$id]['lumps'], $over)];
        }

        return $state;
    }

    /**
     * Cena položky před slevou, se kterou se vrátí přesně `$amount` haléřů: řemeslník říká, kolik peněz se vrací, a sleva se
     * na řečenou částku podruhé neuplatní (zakladatel 31. 12. 2026). O haléř vyšší cena změní částku po slevě nejvýš o haléř,
     * takže taková cena vždy existuje; bere se největší, aby s poslední vrácenou částkou nezbylo ani z ceny před slevou nic.
     * Bez slev je to řečená částka sama. Částku mimo cenu položky nechá, odmítnou ji kontroly opravy.
     *
     * @param  array<int, InvoiceLine>  $invoiceLines
     * @param  array<string, LineState>  $state  stav řádků před opravou
     *
     * @throws Rejection `credit_exceeds_invoice`, když položka po slevě a dřívějších dobropisech tolik nestojí
     */
    private static function beforeDiscounts(array $invoiceLines, array $state, int $position, int $amount): int
    {
        $most = self::lineAmount($invoiceLines[$position], $state[$invoiceLines[$position]['id']]);
        if ($amount < 1 || $amount > $most) {
            return $amount;
        }
        if ($amount > self::returned($invoiceLines, $state, $position, $most)) {
            throw new Rejection('credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.', ['line' => $position]);
        }
        $least = $amount;
        while ($least < $most) {
            $middle = intdiv($least + $most + 1, 2);
            if (self::returned($invoiceLines, $state, $position, $middle) <= $amount) {
                $least = $middle;
            } else {
                $most = $middle - 1;
            }
        }

        return $least;
    }

    /**
     * Kolik zákazník po slevách dostane zpět, když se z položky vrátí `$price` haléřů ceny před slevou.
     *
     * @param  array<int, InvoiceLine>  $invoiceLines
     * @param  array<string, LineState>  $state
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function returned(array $invoiceLines, array $state, int $position, int $price): int
    {
        $id = $invoiceLines[$position]['id'];
        $after = [...$state, $id => ['quantity' => $state[$id]['quantity'], 'lumps' => ExactAmount::subtract($state[$id]['lumps'], $price)]];

        return ExactAmount::subtract(self::total($invoiceLines, self::settled($invoiceLines, $state)), self::total($invoiceLines, self::settled($invoiceLines, $after)));
    }

    /**
     * Součet částek řádků `$lines` ve stavu `$state`.
     *
     * @param  array<int, InvoiceLine>  $lines
     * @param  array<string, LineState>  $state
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function total(array $lines, array $state): int
    {
        return ExactAmount::sum(array_values(array_map(fn (array $line): int => self::lineAmount($line, $state[$line['id']]), $lines)));
    }

    /** @param  InvoiceLine  $line */
    private static function isDiscount(array $line): bool
    {
        return $line['origin'] === QuoteLine::DISCOUNT;
    }

    /**
     * Skupina rekapitulace řádku: režim, kód a sazba DPH.
     *
     * @param  InvoiceLine  $line
     */
    private static function group(array $line): string
    {
        return "{$line['vat_mode']}|{$line['vat_code']}|{$line['vat_rate_bp']}";
    }

    /**
     * Částka řádku na faktuře před dobropisy.
     *
     * @param  InvoiceLine  $line
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function original(array $line): int
    {
        return self::item($line, $line['quantity'], $line['unit_price'])->amount();
    }

    /**
     * Strop položky napříč dobropisy: po všech opravách nesmí jít pod nulu zbylé množství ani částka položky (zbylé
     * množství za cenu položky plus opravy částkou).
     *
     * @param  InvoiceLine  $original
     * @param  LineState  $after  stav položky po všech opravách včetně nové
     *
     * @throws Rejection `credit_exceeds_invoice`
     */
    private static function assertWithinLine(int $position, array $original, array $after): void
    {
        $amount = self::lineAmount($original, $after);
        if ($amount < 0 || bccomp($after['quantity'], '0', 3) < 0) {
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
