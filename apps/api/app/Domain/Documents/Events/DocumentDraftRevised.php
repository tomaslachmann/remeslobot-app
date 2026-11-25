<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Položky konceptu dokladu se přepsaly novou verzí (#1487). Log nese vazby, typ ({@see BelongsToDocument}), novou verzi
 * konceptu a počet položek po úpravě; názvy, ceny ani částky v něm nejsou (obsah dokladu je osobní údaj).
 */
final class DocumentDraftRevised implements EventType, LinksAggregates
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.draft_revised';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'doc_type' => Field::code(), 'version' => Field::integer(), 'line_count' => Field::integer()];
    }
}
