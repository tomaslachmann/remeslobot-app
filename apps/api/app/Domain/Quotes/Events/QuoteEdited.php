<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/** Obsah nabídky se změnil: koncept na místě, nebo nový koncept po odeslané verzi. Log nese jen vazby a číslo verze ({@see BelongsToQuote}). */
final class QuoteEdited implements LinksAggregates, TellsConversation
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.edited';
    }

    public function toldFacts(array $events): array
    {
        return array_column(array_map(fn (StoredEvent $event): array => [$event->id, [
            'action' => 'quote_edited', 'quote_id' => $event->aggregateId,
            'job_id' => $event->payload['job_id'], 'revision_no' => $event->payload['revision_no'],
        ]], $events), 1, 0);
    }
}
