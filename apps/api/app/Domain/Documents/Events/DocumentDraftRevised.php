<?php

namespace App\Domain\Documents\Events;

use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/**
 * Položky konceptu dokladu se přepsaly novou verzí (#1487). Log nese vazby, typ ({@see BelongsToDocument}), novou verzi
 * konceptu, počet položek po úpravě a kódy změn ({@see DraftLines::changes()}: která položka podle pořadí přibyla,
 * zmizela, nebo které její pole se změnilo, i zdroj přeúčtování `source`, #1464); názvy, ceny ani částky v něm nejsou
 * (obsah dokladu je osobní údaj).
 */
final class DocumentDraftRevised implements LinksAggregates, TellsConversation
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.draft_revised';
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'doc_type' => Field::code(), 'version' => Field::integer(), 'line_count' => Field::integer(),
            'changes' => Field::lineChanges(...DraftLine::FIELDS, ...[DraftLine::SOURCE])];
    }

    public function toldFacts(array $events): array
    {
        return array_column(array_map(fn (StoredEvent $event): array => [$event->id, [
            'action' => 'document_draft_revised', 'document_id' => $event->aggregateId,
            'doc_type' => $event->payload['doc_type'], 'changes' => $event->payload['changes'],
        ]], $events), 1, 0);
    }
}
