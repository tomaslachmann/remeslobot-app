<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/**
 * Zákazník odmítl verzi nabídky (#1542), nebo nabídka čekala a zakázka je ztracená (#1534, aktér je ten, kdo ji uzavřel);
 * `revision_id` je verze, kterou zákazník viděl. Důvod je text zákazníka, v logu není ({@see BelongsToQuote}).
 */
final class QuoteDeclined implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.declined';
    }
}
