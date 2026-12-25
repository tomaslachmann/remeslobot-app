<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/**
 * Neodeslaná úprava odeslané nabídky se zahodila, nabídka i její odeslané verze zůstaly; `revision_id` je zahozená úprava
 * ({@see BelongsToQuote}). Smazání celé nabídky, která nikdy neodešla, je {@see QuoteDraftDeleted}.
 */
final class QuoteEditDiscarded implements EventType, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.edit_discarded';
    }
}
