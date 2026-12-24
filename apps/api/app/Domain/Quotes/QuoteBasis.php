<?php

namespace App\Domain\Quotes;

use App\Domain\Documents\Billing\DocumentBilling;

/**
 * Nabídka, která je podkladem a výmaz zákazníka ji nechá (#1569): přijatá, a odeslaná u zakázky s vystaveným dokladem,
 * i když ji v systému nikdo nepřijal (zakladatel 24. 12. 2026: „Nechat nabídku, když je k zakázce faktura“). Platí to
 * i vedle přijaté: vícepráce jsou další nabídka téže zakázky (ADR 0002) a zákazník je mohl odsouhlasit jen ústně.
 * Podkladem je u přijaté verze, kterou zákazník přijal, jinak poslední odeslaná. Nabídka, která nikdy neodešla,
 * podklad není.
 */
final class QuoteBasis
{
    /**
     * @param  iterable<Quote>  $quotes
     * @return array<string, string> ID nabídky => ID verze; nabídka, která podkladem není, chybí
     */
    public static function revisionsOf(iterable $quotes): array
    {
        $basis = $sent = [];
        foreach ($quotes as $quote) {
            if ($quote->accepted_revision_id !== null) {
                $basis[$quote->id] = $quote->accepted_revision_id;
            } elseif ($quote->state !== Quote::DRAFT) {
                $sent[$quote->id] = $quote->job_id;
            }
        }
        $invoiced = [];
        foreach (DocumentBilling::issuedForJobs(array_values(array_unique($sent))) as $document) {
            $invoiced[] = $document->job_id;
        }
        foreach (SentQuotes::latestOf(array_keys(array_intersect($sent, $invoiced))) as $quoteId => $revision) {
            $basis[$quoteId] = $revision->id;
        }

        return $basis;
    }
}
