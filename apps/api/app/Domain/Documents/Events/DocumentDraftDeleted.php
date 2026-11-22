<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Koncept dokladu se smazal; číslo neměl, takže v řadě nic nechybí ({@see BelongsToDocument}). */
final class DocumentDraftDeleted implements EventType, LinksAggregates
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.draft_deleted';
    }
}
