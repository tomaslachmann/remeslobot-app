<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Nabídka, která nikdy neodešla, se smazala i s konceptem; `revision_id` je smazaný koncept ({@see BelongsToQuote}). */
final class QuoteDraftDeleted implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.draft_deleted';
    }
}
