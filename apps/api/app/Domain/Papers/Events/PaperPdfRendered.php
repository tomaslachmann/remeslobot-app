<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Soubor verze dokumentu je vykreslený a uložený, PDF (#2286) i Word (#2287): jen vazby na soubor a řádek
 * `paper_renders` ({@see BelongsToPaper}). Formát je v tom řádku; jméno události zůstalo z doby, kdy bylo jen PDF.
 */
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
