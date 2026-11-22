<?php

namespace App\Domain\Quotes;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Čtení odeslaných nabídek pro jiné moduly (#1295): kdy zakázce naposledy odešla nabídka, na kterou čeká
 * zákazník, které nabídky zakázky odešly a jejich poslední odeslané verze (#274), v kolika odeslaných nabídkách je položka ceníku a poslední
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
        $revisions = QuoteRevision::query()->select(DB::raw('distinct on (quote_id) quote_revisions.*'))
            ->whereIn('quote_id', $quoteIds)->whereNotNull('sent_at')->orderBy('quote_id')->orderByDesc('revision_no')->get();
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
        $ids = Quote::query()->where('job_id', $jobId)
            ->whereExists(fn (QueryBuilder $sent) => $sent->from('quote_revisions')->whereColumn('quote_revisions.company_id', 'quotes.company_id')
                ->whereColumn('quote_revisions.quote_id', 'quotes.id')->whereNotNull('quote_revisions.sent_at'))
            ->orderBy('created_at')->orderBy('id')->pluck('id')->all();

        return $ids;
    }

    /**
     * V kolika různých nabídkách s odeslanou verzí je položka ceníku. Položka bez použití ve výsledku není.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int> podle ID položky ceníku
     */
    public static function priceListUses(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        /** @var list<object{price_list_item_id: string, uses: int}> $rows */
        $rows = DB::table('quote_lines')
            ->join('quote_revisions', fn (JoinClause $join) => $join->on('quote_revisions.company_id', '=', 'quote_lines.company_id')
                ->on('quote_revisions.id', '=', 'quote_lines.revision_id'))
            ->whereNotNull('quote_revisions.sent_at')
            ->whereIn('quote_lines.price_list_item_id', $itemIds)
            ->groupBy('quote_lines.price_list_item_id')
            ->selectRaw('quote_lines.price_list_item_id, count(distinct quote_revisions.quote_id)::integer as uses')
            ->get()
            ->all();

        return array_column($rows, 'uses', 'price_list_item_id');
    }
}
