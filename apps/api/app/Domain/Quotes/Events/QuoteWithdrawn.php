<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Jobs\Events\CuesLinkedJob;

/** Řemeslník stáhl odeslanou nabídku (#1541); `revision_id` je poslední odeslaná verze ({@see BelongsToQuote}). */
final class QuoteWithdrawn implements Cueing, LinksAggregates
{
    use BelongsToQuote, CuesLinkedJob;

    public function name(): string
    {
        return 'quote.withdrawn';
    }
}
