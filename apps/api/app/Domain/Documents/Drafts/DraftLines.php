<?php

namespace App\Domain\Documents\Drafts;

use App\Domain\Actions\Rejection;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Lines\DocumentLines;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Položky konceptu faktury s částkami (CONTEXT: Koncept; #1487): ověřené položky ({@see DraftLine::forTotals()}),
 * položky výpočtu a součty z `DocumentTotals`, nic víc. Peníze nepočítá. Úprava konceptu je zapíše celé
 * ({@see write()}) a vystavení je přečte ({@see of()}, {@see DocumentContent::fromDraft()}); jiný zdroj obsahu
 * faktury před vystavením není.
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
     */
    private function __construct(
        public array $lines,
        public array $items,
        public ComputedTotals $totals,
        public string $priceBasis,
        private LocalDate $taxableDate,
        private PaymentMethod $method,
    ) {}

    /**
     * Ověří položky v pořadí seznamu a spočítá jejich součty k dni plnění `$taxableDate` se způsobem platby `$method`.
     * Odmítnutí položky nese v datech její pořadí (`line`, od 1).
     *
     * @param  list<DraftLine>  $lines
     *
     * @throws Rejection `document_lines_required`, `unknown_price_list_item`, odmítnutí položky ({@see DraftLine::forTotals()})
     *                   a výpočtu (`DocumentTotals`)
     */
    public static function priced(array $lines, CompanyPrices $prices, LocalDate $taxableDate, PaymentMethod $method): self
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

        return new self($lines, $items, DocumentTotals::compute($items, $prices->priceBasis, $taxableDate, $method, $prices->rates), $prices->priceBasis, $taxableDate, $method);
    }

    /**
     * Položky konceptu `$draft` v pořadí, i se zdrojem (#1464).
     *
     * @return list<DraftLine>
     */
    public static function of(Document $draft): array
    {
        /** @var list<StoredLine> $rows */
        $rows = DB::table('document_lines')->where('document_id', $draft->id)->orderBy('position')
            ->get([...DraftLine::FIELDS, ...DraftLine::SOURCE_COLUMNS])
            ->map(fn (object $row) => (array) $row)->values()->all();

        return array_map(DraftLine::fromRow(...), $rows);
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
     * Položky ve tvaru sloupců `document_lines`, jak je převezme vystavení; sazba je z výpočtu na stejném indexu.
     *
     * @return non-empty-list<ContentLine>
     */
    public function content(): array
    {
        /** @var non-empty-list<ContentLine> $content výpočet má položku na každém indexu */
        $content = array_map(fn (DraftLine $line, LineItem $item, array $computed) => $line->content($item, $computed['vat_rate_bp']), $this->lines, $this->items, $this->totals->lines);

        return $content;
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
     * Přepíše položky konceptu `$draft` těmito ({@see DocumentLines::replace()}) i s příznakem odhadu sazby.
     */
    public function write(Document $draft): void
    {
        DocumentLines::replace($draft, $this->content(), array_map(fn (DraftLine $line) => ['vat_estimated' => $line->vatEstimated], $this->lines));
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
