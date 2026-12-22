<?php

namespace App\Domain\CustomerPortal\Events;

use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/** Příjemce dostal odkaz do portálu zakázky. Log nese jen vazby ({@see BelongsToPortalLink}). */
final class PortalLinkIssued implements LeavesRecordUnchanged, LinksAggregates, TellsConversation
{
    use BelongsToPortalLink;

    public function name(): string
    {
        return 'portal_link.issued';
    }

    public function toldFacts(array $events): array
    {
        return array_column(array_map(fn (StoredEvent $event): array => [$event->id, array_filter([
            'action' => 'portal_link_issued', 'job_id' => $event->payload['job_id'], 'person_id' => $event->payload['person_id'],
        ])], $events), 1, 0);
    }
}
