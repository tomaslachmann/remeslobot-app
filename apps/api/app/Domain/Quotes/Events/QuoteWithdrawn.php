<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Jobs\Events\CuesLinkedJob;

/** Řemeslník stáhl odeslanou nabídku (#1541); `revision_id` je poslední odeslaná verze ({@see BelongsToQuote}). */
final class QuoteWithdrawn implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use BelongsToQuote, CuesLinkedJob;

    public function name(): string
    {
        return 'quote.withdrawn';
    }

    /** Čtení zakázky nese, jestli nabídka čeká na zákazníka; stažená už nečeká a stav zakázky se nemění. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
