<?php

namespace App\Domain\Quotes;

use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Čtení odeslaných nabídek pro jiné moduly (#1295): kdy zakázce naposledy odešla nabídka, na kterou čeká
 * zákazník, které nabídky na něj čekají (#1533), které nabídky zakázky odešly a jejich poslední odeslané verze (#274), použití položek ceníku v odeslaných nabídkách (#1553) a poslední
 * odeslaná verze nabídky (#634). Seznamy vždy jedním dotazem pro celou stránku, ve firmě z `CompanyContext::run()`
 * volajícího (RLS).
 */
final class SentQuotes
{
    /**
     * Zakázky, které mají aspoň jednu nabídku, i rozpracovanou. Hodnota je `sent_at` poslední odeslané verze
     * nabídek ve stavu `sent` (čekají na zákazníka); `null`, když žádná nabídka zakázky na zákazníka nečeká
     * (koncept, schválená, odmítnutá, prošlá). Zakázka bez nabídky ve výsledku není. Přijetí (`AcceptQuote`,
     * #274) převede nabídku ze `sent` do `accepted`, takže čekání na zákazníka tím skončí samo.
     *
     * @param  list<string>  $jobIds
     * @return array<string, CarbonImmutable|null> podle ID zakázky
     */
    public static function awaitingCustomer(array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }
        /** @var list<object{job_id: string, sent_at: string|null}> $rows */
        $rows = DB::table('quotes')
            ->leftJoin('quote_revisions', fn (JoinClause $join) => $join->on('quote_revisions.company_id', '=', 'quotes.company_id')
                ->on('quote_revisions.quote_id', '=', 'quotes.id')
                ->whereNotNull('quote_revisions.sent_at'))
            ->whereIn('quotes.job_id', $jobIds)
            ->groupBy('quotes.job_id')
            ->selectRaw('quotes.job_id, max(quote_revisions.sent_at) filter (where quotes.state = ?) as sent_at', [Quote::SENT])
            ->get()
            ->all();
        $awaiting = [];
        foreach ($rows as $row) {
            $awaiting[$row->job_id] = $row->sent_at === null ? null : CarbonImmutable::parse($row->sent_at);
        }

        return $awaiting;
    }

    /**
     * Poslední odeslaná verze nabídky, tedy ta, kterou zákazník vidí; `null`, když nabídka ještě neodešla.
     * Rozpracovaný koncept nad ní se nečte.
     */
    public static function latest(string $quoteId): ?QuoteRevision
    {
        return self::latestOf([$quoteId])[$quoteId] ?? null;
    }

    /**
     * Poslední odeslané verze nabídek `$quoteIds` ({@see self::latest()}) jedním dotazem; nabídka, která ještě
     * neodešla, ve výsledku není.
     *
     * @param  list<string>  $quoteIds
     * @return array<string, QuoteRevision> podle ID nabídky
     */
    public static function latestOf(array $quoteIds): array
    {
        $latest = [];
        $revisions = self::sentRevisions()->select(DB::raw('distinct on (quote_id) quote_revisions.*'))
            ->whereIn('quote_id', $quoteIds)->orderBy('quote_id')->orderByDesc('revision_no')->get();
        foreach ($revisions as $revision) {
            $latest[$revision->quote_id] = $revision;
        }

        return $latest;
    }

    /**
     * Nabídky zakázky, které už odešly (aspoň jedna verze má `sent_at`), od nejstarší; jedním dotazem.
     *
     * @return list<string> ID nabídek
     */
    public static function ofJob(string $jobId): array
    {
        /** @var list<string> $ids */
        $ids = self::withSentRevision($jobId)->pluck('quotes.id')->all();

        return $ids;
    }

    /**
     * Odeslané nabídky zakázky, jejich stav a číslo poslední odeslané verze.
     *
     * @return list<array{id: string, number: int, state: string}>
     */
    public static function factsOfJob(string $jobId, LocalDate $today): array
    {
        /** @var list<object{id: string, number: int, state: string, valid_until: string|null}> $rows */
        $rows = self::withSentRevision($jobId)->toBase()
            ->get(['quotes.id', 'sent.revision_no as number', 'quotes.state', 'sent.valid_until'])->all();

        return array_map(fn (object $row) => [
            'id' => $row->id,
            'number' => $row->number,
            'state' => QuoteRevision::customerState($row->state, $row->valid_until === null ? null : LocalDate::fromString($row->valid_until), $today),
        ], $rows);
    }

    /**
     * Přijaté nabídky zakázky a verze, kterou zákazník přijal (`accepted_revision_id`), od nejdřív založené nabídky.
     * Jediné čtení přijatých nabídek zakázky: peníze zakázky (#1526), složka hotové zakázky i podklady protokolu.
     *
     * @return array<string, QuoteRevision> podle ID nabídky
     */
    public static function acceptedOfJob(string $jobId): array
    {
        /** @var array<string, string> $accepted */
        $accepted = Quote::query()->where('job_id', $jobId)->where('state', Quote::ACCEPTED)->whereNotNull('accepted_revision_id')
            ->orderBy('created_at')->orderBy('id')->pluck('accepted_revision_id', 'id')->all();
        $revisions = $accepted === [] ? [] : QuoteRevision::query()->findMany(array_values($accepted))->keyBy('id')->all();

        return array_filter(array_map(fn (string $revision) => $revisions[$revision] ?? null, $accepted));
    }

    /**
     * Naposledy založená z odeslaných nabídek zakázky (řadí `quotes.created_at`, ne čas odeslání): stav, jak ho vidí zákazník, a její poslední odeslaná verze (ne rozpracovaný
     * koncept); `null`, dokud žádná nabídka neodešla. Sdílí ji detail termínu v kalendáři a peníze zakázky bez přijaté nabídky (#293, #1526).
     *
     * @return array{state: string, revision: QuoteRevision}|null
     */
    public static function newestOfJob(string $jobId, LocalDate $today): ?array
    {
        $facts = self::factsOfJob($jobId, $today);
        if ($facts === []) {
            return null;
        }
        $newest = $facts[array_key_last($facts)];

        return ['state' => $newest['state'], 'revision' => self::latest($newest['id']) ?? throw new LogicException("Odeslaná nabídka {$newest['id']} nemá odeslanou verzi.")];
    }

    /**
     * Nabídky čekající na zákazníka (stav `sent`) s poslední odeslanou verzí, od nejstaršího odeslání, nejvýš `$limit`;
     * jen zakázek `$jobIds`, nebo celé firmy (`null`). Přijatá, odmítnutá ani stažená nabídka mezi nimi není (#1533).
     * Verze nese jen sloupce snímku, které čtení odeslané verze potřebuje (číslo, odeslání, platnost, součty, měna).
     *
     * @param  list<string>|null  $jobIds
     * @return list<array{id: string, job_id: string, revision: QuoteRevision}>
     */
    public static function awaiting(?array $jobIds, int $limit): array
    {
        if ($jobIds === [] || $limit <= 0) {
            return [];
        }
        $query = self::sentRevisionOf(Quote::query()->where('quotes.state', Quote::SENT))
            ->when($jobIds !== null, fn (Builder $query) => $query->whereIn('quotes.job_id', $jobIds ?? []));
        /** @var list<object{id: string, job_id: string, revision_id: string, revision_no: int, sent_at: string, valid_until: string|null, totals: string, currency: string}> $rows */
        $rows = $query->reorder()->orderBy('sent.sent_at')->orderBy('quotes.id')->limit($limit)->toBase()
            ->get(['quotes.id', 'quotes.job_id', 'sent.id as revision_id', 'sent.revision_no', 'sent.sent_at', 'sent.valid_until', 'sent.totals', 'sent.currency'])->all();

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'job_id' => $row->job_id,
            'revision' => (new QuoteRevision)->newFromBuilder([
                'id' => $row->revision_id,
                'quote_id' => $row->id,
                'revision_no' => $row->revision_no,
                'sent_at' => $row->sent_at,
                'valid_until' => $row->valid_until,
                'totals' => $row->totals,
                'currency' => $row->currency,
            ]),
        ], $rows);
    }

    /** @return Builder<Quote> */
    private static function withSentRevision(string $jobId): Builder
    {
        return self::sentRevisionOf(Quote::query()->where('job_id', $jobId));
    }

    /**
     * Nabídky z `$quotes`, které už odešly, s poslední odeslanou verzí jako `sent`, od nejstarší nabídky.
     *
     * @param  Builder<Quote>  $quotes
     * @return Builder<Quote>
     */
    private static function sentRevisionOf(Builder $quotes): Builder
    {
        $revision = self::sentRevisions()->select('id', 'revision_no', 'valid_until', 'sent_at', 'totals', 'currency')
            ->whereColumn('quote_revisions.company_id', 'quotes.company_id')
            ->whereColumn('quote_revisions.quote_id', 'quotes.id')
            ->orderByDesc('revision_no')->limit(1);

        return $quotes->joinLateral($revision, 'sent')
            ->orderBy('quotes.created_at')->orderBy('quotes.id');
    }

    /** @return Builder<QuoteRevision> */
    private static function sentRevisions(): Builder
    {
        return QuoteRevision::query()->whereNotNull('sent_at');
    }

    /**
     * Použití položek ceníku v odeslaných nabídkách jako řádky `price_list_item_id` a `used_in` (ID nabídky; nabídka
     * s víc odeslanými verzemi nebo řádky je tu víckrát, počítá se `distinct`). Jen dotaz, ať ho čtenář ceníku složí
     * s jinými použitími do jednoho dotazu (#1553).
     *
     * @param  list<string>  $itemIds
     */
    public static function priceListUseRows(array $itemIds): QueryBuilder
    {
        return DB::table('quote_lines')
            ->join('quote_revisions', fn (JoinClause $join) => $join->on('quote_revisions.company_id', '=', 'quote_lines.company_id')
                ->on('quote_revisions.id', '=', 'quote_lines.revision_id'))
            ->whereNotNull('quote_revisions.sent_at')
            ->whereIn('quote_lines.price_list_item_id', $itemIds)
            ->select('quote_lines.price_list_item_id', 'quote_revisions.quote_id as used_in');
    }
}
