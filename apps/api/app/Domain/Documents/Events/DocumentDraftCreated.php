<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Vznikl koncept dokladu, zatím bez čísla. Log nese jen vazby a typ ({@see BelongsToDocument}). */
final class DocumentDraftCreated implements EventType, LinksAggregates
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.draft_created';
    }
}
