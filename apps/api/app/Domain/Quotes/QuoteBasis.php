<?php

namespace App\Domain\Quotes;

use App\Domain\Documents\Billing\DocumentBilling;

/**
 * Nabídka, která je podkladem a výmaz zákazníka ji nechá (#1569): přijatá. Nemá-li zakázka žádnou přijatou a má vystavený
 * doklad, je podkladem každá, která odešla, protože z dat nejde poznat, podle které se fakturovalo (zakladatel
 * 24. 12. 2026: „Nechat nabídku, když je k zakázce faktura“ a zásada „důkaz zůstává (přijaté, podepsané, odeslané
 * k vyfakturované zakázce), vše ostatní mizí“). Podkladem je u přijaté verze, kterou zákazník přijal, jinak poslední
 * odeslaná. Nabídka, která nikdy neodešla, podklad není.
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
        // Přijatá se hledá v celé zakázce, ne jen v `$quotes`: volající se smí zeptat i na jedinou nabídku.
        $jobIds = array_values(array_unique($sent));
        $undecided = array_values(array_diff($jobIds, array_keys(SentQuotes::acceptedOfJobs($jobIds))));
        $invoiced = [];
        foreach (DocumentBilling::issuedForJobs($undecided) as $document) {
            $invoiced[] = $document->job_id;
        }
        foreach (SentQuotes::latestOf(array_keys(array_intersect($sent, $invoiced))) as $quoteId => $revision) {
            $basis[$quoteId] = $revision->id;
        }

        return $basis;
    }
}
