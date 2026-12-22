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
        $facts = [];
        foreach ($events as $event) {
            /** @var array{job_id: string|null, person_id: string} $payload */
            $payload = $event->payload;
            $facts[$event->id] = array_filter(['action' => 'portal_link_issued', 'job_id' => $payload['job_id'], 'person_id' => $payload['person_id']]);
        }

        return $facts;
    }
}
