<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Company\CompanyRoles;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;

/**
 * Přijaté nabídky zakázky ve čtení zakázky ({@see SentQuotes::acceptedOfJob()}), ať Bára ví, z čeho fakturu vystavit:
 * `quoted_at` je jen nabídka, na kterou zákazník teprve čeká. Stav zakázky nerozhoduje, stejně jako u faktury (ADR 0002).
 * Nabídka jde adresou: položky podle ní Bára přečte, `propose_invoice` ji bere v `quote_id` a tah s částkou jde přes
 * kontrolu částek. Peníze vidí jen vlastník a nabídku vymazaného zákazníka Bára nečte (#297), stejně jako
 * {@see JobInvoiceDraft}. Aplikace pole nekreslí. Volá se ve firmě zakázky.
 */
final class JobAcceptedQuotes
{
    /** @return array{accepted_quotes?: non-empty-list<array{address: string, revision_no: int, payable?: string}>} */
    public static function of(Job $job, Actor $actor): array
    {
        $accepted = CompanyRoles::ownerActs($actor) ? SentQuotes::acceptedOfJob($job->id) : [];
        if ($accepted === [] || JobCustomer::erased($job->id)) {
            return [];
        }

        return ['accepted_quotes' => array_map(fn (string $id, QuoteRevision $revision) => [
            'address' => (new RecordAddress(QuotesRecordKind::NAME, $id))->toString(),
            ...$revision->spokenFacts(),
        ], array_keys($accepted), array_values($accepted))];
    }
}
