<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Jobs\Events\CuesLinkedJob;

/** Verze nabídky odešla a databáze ji zafixovala. Log nese jen vazby a číslo verze ({@see BelongsToQuote}). */
final class QuoteSent implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use BelongsToQuote, CuesLinkedJob;

    public function name(): string
    {
        return 'quote.sent';
    }

    /** Odeslaná nabídka čeká na zákazníka: čtení zakázky nese odkdy a větu stavu. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
