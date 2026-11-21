<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Verze nabídky odešla a databáze ji zafixovala. Log nese jen vazby a číslo verze ({@see BelongsToQuote}). */
final class QuoteSent implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.sent';
    }
}
