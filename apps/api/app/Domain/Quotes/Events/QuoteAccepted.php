<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Jobs\Events\CuesLinkedJob;

/**
 * Zákazník přijal verzi nabídky (ADR 0006, #274). `revision_id` je přijatá verze, tedy ta, kterou viděl.
 * Log nese jen vazby a číslo verze ({@see BelongsToQuote}).
 */
final class QuoteAccepted implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use BelongsToQuote, CuesLinkedJob;

    public function name(): string
    {
        return 'quote.accepted';
    }

    /** Čtení zakázky nese, jestli nabídka čeká na zákazníka; přijatá už nečeká. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
