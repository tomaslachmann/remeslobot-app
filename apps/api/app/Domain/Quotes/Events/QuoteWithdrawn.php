<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Řemeslník stáhl odeslanou nabídku (#1541); `revision_id` je poslední odeslaná verze ({@see BelongsToQuote}). */
final class QuoteWithdrawn implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.withdrawn';
    }
}
