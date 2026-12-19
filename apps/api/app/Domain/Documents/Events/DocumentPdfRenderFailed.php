<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * PDF vystaveného dokladu nevzniklo ani po všech pokusech (#1452). Trvalá stopa pro ruční kontrolu v administraci
 * (zakladatel 25. 11. 2026). Nese jen vazby, počet pokusů a druh výjimky (`render_failed`), ne její text ani obsah
 * dokladu. Na doklad je nejvýš jedna.
 */
final class DocumentPdfRenderFailed implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.pdf_render_failed';
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'doc_type' => Field::code(), 'attempts' => Field::integer(), 'exception' => Field::code()];
    }
}
