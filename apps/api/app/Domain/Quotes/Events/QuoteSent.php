<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;

/** Verze nabídky odešla a databáze ji zafixovala. Log nese jen vazby a číslo verze ({@see BelongsToQuote}). */
final class QuoteSent implements Cueing, LinksAggregates
{
    use BelongsToQuote, CuesQuoteJob;

    public function name(): string
    {
        return 'quote.sent';
    }
}
