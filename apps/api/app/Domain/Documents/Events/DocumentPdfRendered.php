<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * PDF vystaveného dokladu je vyrenderované a uložené (#1452): soubor v modulu Files a řádek `document_renders`,
 * který se už nemění. Log nese jen vazby (zakázka, typ dokladu, soubor, záznam renderu), obsah dokladu ani PDF ne.
 */
final class DocumentPdfRendered implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.pdf_rendered';
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'doc_type' => Field::code(), 'file_id' => Field::id(), 'render_id' => Field::id()];
    }
}
