<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * PDF odeslané verze nabídky je vyrenderované a uložené (#2008): soubor v modulu Files a řádek `quote_renders`,
 * který se už nemění. Log nese jen vazby (zakázka, verze, soubor, záznam renderu), obsah nabídky ne (ADR 0040).
 */
final class QuotePdfRendered implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.pdf_rendered';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'revision_id' => Field::id(), 'file_id' => Field::id(), 'render_id' => Field::id()];
    }
}
