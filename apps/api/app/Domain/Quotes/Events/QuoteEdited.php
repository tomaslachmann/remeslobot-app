<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Obsah nabídky se změnil: koncept na místě, nebo nový koncept po odeslané verzi. Log nese jen vazby a číslo verze ({@see BelongsToQuote}). */
final class QuoteEdited implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.edited';
    }
}
