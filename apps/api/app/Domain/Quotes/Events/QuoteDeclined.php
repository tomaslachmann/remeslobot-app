<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Zákazník odmítl verzi nabídky (#1542); `revision_id` je verze, kterou viděl. Důvod je text zákazníka, v logu není ({@see BelongsToQuote}). */
final class QuoteDeclined implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.declined';
    }
}
