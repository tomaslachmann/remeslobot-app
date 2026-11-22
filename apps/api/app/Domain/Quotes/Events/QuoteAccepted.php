<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/**
 * Zákazník přijal verzi nabídky (ADR 0006, #274). `revision_id` je přijatá verze, tedy ta, kterou viděl.
 * Log nese jen vazby a číslo verze ({@see BelongsToQuote}).
 */
final class QuoteAccepted implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.accepted';
    }
}
