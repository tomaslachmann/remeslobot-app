<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** PDF verze dokumentu je vykreslené a uložené (#2286): jen vazby na soubor a řádek `paper_renders` ({@see BelongsToPaper}). */
final class PaperPdfRendered implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToPaper;

    public function name(): string
    {
        return 'paper.pdf_rendered';
    }

    public function payload(): array
    {
        return [...self::owner(), 'number' => Field::integer(), 'file_id' => Field::id(), 'render_id' => Field::id()];
    }
}
