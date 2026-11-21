<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Nabídka vznikla s první verzí (konceptem). Log nese jen vazby a číslo verze ({@see BelongsToQuote}). */
final class QuoteCreated implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.created';
    }
}
