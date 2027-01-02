<?php

namespace App\Domain\Documents\Drafts;

use App\Domain\Actions\Rejection;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Lines\DocumentLines;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Položky konceptu faktury s částkami (CONTEXT: Koncept; #1487): ověřené položky ({@see DraftLine::forTotals()}),
 * položky výpočtu a součty z `DocumentTotals`, nic víc. Peníze nepočítá. Úprava konceptu je zapíše celé
 * ({@see write()}) a vystavení je přečte ({@see of()}, {@see DocumentContent::fromDraft()}); jiný zdroj obsahu
 * faktury před vystavením není.
 *
 * Slevy (#2563) drží koncept všechny tak, jak je řemeslník řekl (`documents.discounts`), stejně jako verze nabídky: řádky
 * slev z toho, co z nich je k dispozici ({@see DiscountsLeft}), při každém ocenění dopočítá týž modul ({@see DiscountLines::applied()}), takže po úpravě položek koruny
 * zůstanou a procenta se přepočtou. Položky ({@see $lines}) řádky slev neobsahují; řádky dokladu i s nimi dává
 * {@see content()} a součty ({@see $totals}) jsou součty těchto řádků.
 *
 * @phpstan-import-type ContentLine from DocumentContent
 * @phpstan-import-type StoredLine from DraftLine
 */
final readonly class DraftLines
{
    /**
     * @param  non-empty-list<DraftLine>  $lines
     * @param  list<LineItem>  $items  položky výpočtu ve stejném pořadí
     * @param  string  $priceBasis  základ ceny firmy, se kterým se počítalo
     * @param  LocalDate  $taxableDate  den plnění, ke kterému se počítalo
     * @param  PaymentMethod  $method  způsob platby, se kterým se počítalo
     * @param  list<QuoteLine>  $rows  řádky dokladu v pořadí: položky a mezi nimi řádky slev
     */
    private function __construct(
        public array $lines,
        public array $items,
        public ComputedTotals $totals,
        public string $priceBasis,
        private LocalDate $taxableDate,
        private PaymentMethod $method,
        private array $rows,
    ) {}

    /**
     * Ověří položky v pořadí seznamu a spočítá jejich součty k dni plnění `$taxableDate` se způsobem platby `$method`.
     * Odmítnutí položky nese v datech její pořadí (`line`, od 1). Ze slev `$discounts` dopočítá řádky slev.
     *
     * @param  list<DraftLine>  $lines
     * @param  array<int, AppliedDiscount>  $discounts  slevy k dispozici ({@see DiscountsLeft}) podle pořadí mezi slevami dokladu
     *
     * @throws Rejection `document_lines_required`, `unknown_price_list_item`, odmítnutí položky ({@see DraftLine::forTotals()}),
     *                   výpočtu (`DocumentTotals`) a slevy ({@see DiscountLines::applied()})
     */
    public static function priced(array $lines, CompanyPrices $prices, LocalDate $taxableDate, PaymentMethod $method, array $discounts = []): self
    {
        if ($lines === []) {
            throw new Rejection('document_lines_required', 'Doklad potřebuje aspoň jednu položku.');
        }
        $items = [];
        foreach ($lines as $index => $line) {
            try {
                $items[] = $line->forTotals($prices);
            } catch (Rejection $rejection) {
                throw new Rejection($rejection->reasonCode, $rejection->getMessage(), [...$rejection->data, 'line' => $index + 1]);
            }
        }
        self::assertItemsExist($lines);
        $totals = DocumentTotals::compute($items, $prices->priceBasis, $taxableDate, $method, $prices->rates);
        $quoted = array_map(fn (DraftLine $line, LineItem $item): QuoteLine => $line->quoteLine($item), $lines, $items);
        [$rows, $totals] = DiscountLines::applied($quoted, $totals, $discounts, $prices->priceBasis, $taxableDate, $method, $prices->rates);

        return new self($lines, $items, $totals, $prices->priceBasis, $taxableDate, $method, $rows);
    }

    /**
     * Položky konceptu `$draft` v pořadí, i se zdrojem (#1464) a klíčem řádku. Řádky slev mezi nimi nejsou: nejsou to
     * položky a dopočítá je ocenění ze slev konceptu ({@see Document::discounts()}).
     *
     * @return list<DraftLine>
     */
    public static function of(Document $draft): array
    {
        /** @var list<StoredLine> $rows */
        $rows = DB::table('document_lines')->where('document_id', $draft->id)->where('origin', '<>', QuoteLine::DISCOUNT)->orderBy('position')
            ->get([...DraftLine::FIELDS, ...DraftLine::SOURCE_COLUMNS, 'line_key'])
            ->map(fn (object $row) => (array) $row)->values()->all();

        return array_map(DraftLine::fromRow(...), $rows);
    }

    /**
     * Slevy `$discounts` slovy, jak je řemeslník řekl, s názvy položek `$lines`: „500 Kč“, „10 % na položku „Obklad““.
     * Pro věty Báry; nic se nepočítá.
     *
     * @param  array<int, AppliedDiscount>  $discounts
     * @param  list<DraftLine>  $lines  položky, mezi kterými se hledá položka slevy podle klíče řádku
     * @return list<string>
     */
    public static function spokenDiscounts(array $discounts, array $lines): array
    {
        // Název položky se hledá jen podle klíče; režim DPH k němu potřeba není.
        $named = array_map(fn (DraftLine $line): QuoteLine => new QuoteLine($line->name, $line->quantity, $line->unit, $line->unitPrice, '', $line->vatCode, $line->origin, key: $line->key), $lines);

        return array_map(fn (AppliedDiscount $discount): string => $discount->spoken($named), array_values($discounts));
    }

    /**
     * Položky verze nabídky `$revision` v pořadí jako položky konceptu: řádky z jediného čtení položek verze
     * ({@see QuoteRevision::items()}) převede {@see DraftLine::fromRow()} jako u konceptu faktury (úprava větou #1529
     * i na kartě #1536). Řádky slev mezi nimi nejsou: nejsou to položky a dopočítá je zápis verze (#2444).
     *
     * @return list<DraftLine>
     */
    public static function ofRevision(QuoteRevision $revision): array
    {
        /** @var list<StoredLine> $rows `quote_lines` mají sloupce položky konceptu se stejnými typy */
        $rows = $revision->items();

        return array_map(DraftLine::fromRow(...), $rows);
    }

    /**
     * Řádky dokladu ve tvaru sloupců `document_lines`, jak je převezme vystavení: položky a mezi nimi řádky slev; sazba
     * je z výpočtu na stejném indexu.
     *
     * @return non-empty-list<ContentLine>
     */
    public function content(): array
    {
        $content = [];
        $next = 0;
        foreach ($this->rows as $index => $row) {
            $rate = $this->totals->lines[$index]['vat_rate_bp'];
            // Řádek slevy položku konceptu nemá: nese jen to, co mu dal výpočet slevy, i s klíčem položky, na kterou sleva je.
            $content[] = $row->origin === QuoteLine::DISCOUNT
                ? [...(new DraftLine($row->name, $row->quantity, $row->unit, $row->unitPrice, $row->vatCode, $row->origin))->content(new LineItem($row->quantity, $row->unitPrice, $row->vatMode, $row->vatCode), $rate), 'discounted_line_key' => $row->discountedKey, 'discount_no' => $row->discountNo, 'discount_given' => $row->discountGiven, 'discount_share' => $row->discountShare]
                : [...$this->lines[$next]->content($this->items[$next++], $rate), 'discount_share' => $row->discountShare];
        }
        /** @var non-empty-list<ContentLine> $content doklad má aspoň jednu položku */

        return $content;
    }

    /**
     * Je sazba řádku dokladu jen odhad? Ve stejném pořadí jako {@see content()}; řádek slevy odhad nemá, položka s odhadem
     * slevu nedostane dřív, než je sazba jasná (vystavení ji nepřevezme).
     *
     * @return list<bool>
     */
    public function estimated(): array
    {
        $estimated = [];
        $next = 0;
        foreach ($this->rows as $row) {
            $estimated[] = $row->origin !== QuoteLine::DISCOUNT && $this->lines[$next++]->vatEstimated;
        }

        return $estimated;
    }

    /**
     * Obsah verze nabídky z týchž položek ({@see DraftLine::quoteLine()}; #1528) s platností `$validUntil`. Den plnění
     * a způsob platby jsou ty, se kterými se položky ocenily, takže součty, které `QuoteContent` spočítá znovu, jsou
     * součty těchto položek (#1529).
     */
    public function quoteContent(?string $validUntil): QuoteContent
    {
        $lines = array_map(fn (DraftLine $line, LineItem $item) => $line->quoteLine($item), $this->lines, $this->items);

        return new QuoteContent($lines, $this->priceBasis, (string) $this->taxableDate, $validUntil, $this->method);
    }

    /**
     * Přepíše řádky konceptu `$draft` těmito ({@see DocumentLines::replace()}) i s příznakem odhadu sazby. Slevy konceptu
     * nemění: drží je všechny, i když teď na dokladu některá není.
     */
    public function write(Document $draft): void
    {
        DocumentLines::replace($draft, $this->content(), array_map(fn (bool $estimated) => ['vat_estimated' => $estimated], $this->estimated()));
    }

    /**
     * Co se proti položkám `$before` změnilo, bez hodnot: položky se párují podle pořadí na dokladu (stabilní klíč
     * položka nemá, úprava posílá celý seznam), změněná nese kódy polí ({@see DraftLine::changedFields()}), položka
     * navíc je přidaná a chybějící odebraná. Pořadí `line` je od 1.
     *
     * @param  list<DraftLine>  $before
     * @return list<array{line: int, change: 'added'|'removed'|'changed', fields: list<string>}>
     */
    public function changes(array $before): array
    {
        $changes = [];
        foreach ($this->lines as $index => $line) {
            $fields = isset($before[$index]) ? $line->changedFields($before[$index]) : [];
            if (! isset($before[$index]) || $fields !== []) {
                $changes[] = ['line' => $index + 1, 'change' => isset($before[$index]) ? 'changed' : 'added', 'fields' => $fields];
            }
        }
        foreach (array_keys(array_slice($before, count($this->lines), preserve_keys: true)) as $index) {
            $changes[] = ['line' => $index + 1, 'change' => 'removed', 'fields' => []];
        }

        return $changes;
    }

    /**
     * Položky ceníku, na které položky odkazují, ve firmě existují. Položku cizí firmy RLS nevrátí, takže neprojde
     * stejně jako neexistující. Odmítnutí nese pořadí první položky s neznámým odkazem (`line`, od 1).
     *
     * @param  non-empty-list<DraftLine>  $lines
     *
     * @throws Rejection `unknown_price_list_item`
     */
    private static function assertItemsExist(array $lines): void
    {
        // Databáze má typ `uuid`, takže totéž ID ve velkých i malých písmenech je jedna položka.
        $ids = array_values(array_unique(array_map(strtolower(...), array_filter(array_map(fn (DraftLine $line) => $line->priceListItemId, $lines), 'is_string'))));
        /** @var list<string> $known */
        $known = $ids === [] ? [] : PriceListItem::query()->whereIn('id', $ids)->pluck('id')->all();
        $known = array_map(strtolower(...), $known);

        foreach ($lines as $index => $line) {
            if ($line->priceListItemId !== null && ! in_array(strtolower($line->priceListItemId), $known, true)) {
                throw new Rejection('unknown_price_list_item', 'Položka ceníku u položky dokladu neexistuje.', ['line' => $index + 1]);
            }
        }
    }
}
