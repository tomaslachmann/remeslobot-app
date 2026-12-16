<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;

/** Verze nabídky je odmítnutá; `revision_id` je verze, kterou zákazník viděl. Odmítá zákazník v portálu (#1542), nebo ztráta zakázky (#1534), kdo to byl, říká aktér události. Důvod je text zákazníka, v logu není ({@see BelongsToQuote}). */
final class QuoteDeclined implements Cueing, LinksAggregates
{
    use BelongsToQuote, CuesQuoteJob;

    public function name(): string
    {
        return 'quote.declined';
    }
}
