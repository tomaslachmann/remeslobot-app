<?php

namespace App\Domain\Exports\Parts\Quotes;

use App\Domain\Actions\Actor;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\QuotePdfs\QuotePdfsPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Nabídky firmy v každém stavu se všemi verzemi a jejich položkami (#1622), `quotes.json`: i koncept, který ještě
 * neodešel, a neodeslaná úprava nad odeslanou verzí (`sent_at` je `null`). Částky jsou ze snímku verze, nic se
 * nepočítá znovu. PDF odeslaných verzí přidává {@see QuotePdfsPart}.
 *
 * Důvod odmítnutí jsou slova zákazníka a výmaz člověka (#296) je z databáze zatím nemaže, proto ho u nabídky zakázky
 * vymazaného zákazníka nevydá už tahle část.
 * TODO(#1569): až důvod odmítnutí smaže krok výmazu, podmínka `$customerErased` i dotaz na vymazané zákazníky odsud
 * zmizí. Názvy položek nabídky jsou volný text a mohou nést jméno; výmaz je zatím nemění a export je vydává tak, jak
 * jsou v databázi. Jestli je výmaz u konceptu a odmítnuté nabídky smaže, rozhodne #1569, a to ve výmazu, ne tady.
 */
final readonly class QuotesPart implements ExportPart
{
    /**
     * Druhy záznamů Šuplíku v adresách. Jména jsou tu jako data, ne přes třídy druhů z cizí domény (#538); že každé
     * z nich Šuplík zná, hlídá test části.
     */
    private const string QUOTES = 'quotes';

    private const string JOBS = 'jobs';

    private const string PRICE_LIST = 'price_list';

    public function name(): string
    {
        return 'quotes';
    }

    public function title(): string
    {
        return 'Nabídky';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('quotes.json', (new RecordsFile($system))->add(
            fn () => Quote::query(),
            function (Collection $quotes, Timezone $timezone): array {
                // Verze, položky i vymazaní zákazníci se čtou jednou na dávku, ne dotazem na nabídku.
                $all = QuoteRevision::query()->whereIn('quote_id', $quotes->modelKeys())->orderBy('revision_no')->get();
                $revisions = $all->groupBy('quote_id');
                $lines = QuoteRevision::linesOf(array_values($all->map(fn (QuoteRevision $revision) => $revision->id)->all()));
                $erased = Job::query()->whereIn('id', $quotes->pluck('job_id')->unique()->values()->all())
                    ->whereHas('customer', fn (Builder $customer) => $customer->whereNotNull('erased_at'))->pluck('id')->flip();

                return array_values($quotes->map(fn (Quote $quote) => self::record($quote, $revisions->get($quote->id)?->all() ?? [], $lines, $erased->has($quote->job_id), $timezone))->all());
            },
        )->json());
    }

    /**
     * @param  array<int, QuoteRevision>  $revisions  verze nabídky od první
     * @param  array<string, list<array<string, mixed>>>  $lines  položky podle ID verze
     * @return array<string, mixed>
     */
    private static function record(Quote $quote, array $revisions, array $lines, bool $customerErased, Timezone $timezone): array
    {
        $accepted = array_find($revisions, fn (QuoteRevision $revision) => $revision->id === $quote->accepted_revision_id);

        return [
            'address' => RecordsFile::address(self::QUOTES, $quote->id),
            'job' => RecordsFile::address(self::JOBS, $quote->job_id),
            'state' => $quote->state,
            'accepted_revision_no' => $accepted?->revision_no,
            'accepted_at' => RecordsFile::instant($quote->accepted_at, $timezone),
            'decline_reason' => $customerErased ? null : $quote->decline_reason,
            'revisions' => array_values(array_map(fn (QuoteRevision $revision) => self::revision($revision, $lines[$revision->id] ?? [], $timezone), $revisions)),
            'created_at' => RecordsFile::instant($quote->created_at, $timezone),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private static function revision(QuoteRevision $revision, array $lines, Timezone $timezone): array
    {
        return [
            'revision_no' => $revision->revision_no,
            'sent_at' => RecordsFile::instant($revision->sent_at, $timezone),
            'price_basis' => $revision->price_basis,
            'payment_method' => $revision->payment_method,
            'taxable_date' => $revision->taxable_date,
            'valid_until' => $revision->valid_until,
            'currency' => $revision->currency,
            'base' => $revision->totals['base'] ?? null,
            'vat' => $revision->totals['vat'] ?? null,
            'total' => $revision->totals['total'] ?? null,
            'cash_rounding' => $revision->totals['cash_rounding'] ?? null,
            'payable' => $revision->totals['payable'] ?? null,
            'lines' => array_map(fn (array $line) => [
                'position' => $line['position'],
                'name' => $line['name'],
                'quantity' => $line['quantity'],
                'unit' => $line['unit'],
                'unit_price' => $line['unit_price'],
                'vat_mode' => $line['vat_mode'],
                'vat_code' => $line['vat_code'],
                'vat_rate_bp' => $line['vat_rate_bp'],
                'vat_estimated' => $line['vat_estimated'],
                'origin' => $line['origin'],
                'price_list_item' => RecordsFile::address(self::PRICE_LIST, is_string($line['price_list_item_id']) ? $line['price_list_item_id'] : null),
            ], $lines),
        ];
    }
}
