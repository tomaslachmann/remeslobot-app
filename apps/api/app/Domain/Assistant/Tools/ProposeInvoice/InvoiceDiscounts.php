<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;

/**
 * Co má Bára vědět a řemeslníkovi říct o slevě na faktuře z `propose_invoice` (#2563), ze zapsaného konceptu: jakou slevu
 * faktura nese, že ji nese i po nadiktování nových položek, že ji už dostala dřívější faktura z téže nabídky, nebo že
 * faktura z nadiktovaných položek slevu z přijaté nabídky nemá. Volá se ve firmě tahu.
 */
final class InvoiceDiscounts
{
    /** Faktura z přijaté nabídky se slevou. TODO(#746): změna textu pro model bez evalu. */
    public const string FROM_QUOTE = ' Faktura nese i slevu z nabídky: %s. Řádky slevy dopočítá nástroj, mezi položky je neposílej.';

    /** Nové položky v konceptu, který slevu z nabídky už nese (review #2564 S2, L2). TODO(#746): změna textu pro model bez evalu. */
    public const string KEPT = ' Faktura i s těmihle položkami dál nese slevu z přijaté nabídky: %s. Řekni řemeslníkovi, že je v částce odečtená.';

    /** Za větou o slevě, kterou už nese dřívější faktura ({@see DiscountsLeft}). TODO(#746): změna textu pro model bez evalu. */
    public const string TELL = ' Řekni to řemeslníkovi.';

    /** Faktura z nadiktovaných položek k zakázce s přijatou nabídkou se slevou. TODO(#746): změna textu pro model bez evalu. */
    public const string UNDISCOUNTED = ' Zákazník k téhle zakázce přijal nabídku se slevou (quote_id: %s). Tahle faktura je z položek, jak je řekl řemeslník, a slevu z nabídky nenese; '
        .'řekni mu to. Má-li být faktura podle nabídky i se slevou, pošli propose_invoice s jejím quote_id a s lines null.';

    /**
     * Věty o slevě konceptu `$draft` po zápisu, nebo prázdný text.
     *
     * @param  bool  $changed  položky přišly z volání, ne z nabídky ani z konceptu, nebo se mezitím změnilo, kolik slevy je k dispozici
     * @param  list<string>  $given  věty o slevách, které už nese dřívější faktura ({@see DiscountsLeft})
     */
    public static function sentence(Document $draft, bool $fromQuote, bool $changed, array $given): string
    {
        $said = $given === [] ? '' : ' '.implode(' ', $given).self::TELL;
        $carried = DraftLines::spokenDiscounts(DiscountsLeft::ofDraft($draft)->on($lines = DraftLines::of($draft)), $lines);
        if ($carried !== []) {
            return $said.($fromQuote || $changed ? sprintf($fromQuote ? self::FROM_QUOTE : self::KEPT, implode(', ', $carried)) : '');
        }

        // Koncept z nabídky slevu nemá z důvodu, který už zazněl (dřívější faktura, zmizelá položka), nebo ji nabídka nemá.
        return $said.($draft->quote_id === null && $draft->job_id !== null ? self::undiscounted($draft->job_id) : '');
    }

    private static function undiscounted(string $jobId): string
    {
        $discounted = array_keys(array_filter(SentQuotes::acceptedOfJob($jobId), fn (QuoteRevision $revision): bool => $revision->discounts !== []));

        return $discounted === [] ? '' : sprintf(self::UNDISCOUNTED, implode(', ', $discounted));
    }
}
