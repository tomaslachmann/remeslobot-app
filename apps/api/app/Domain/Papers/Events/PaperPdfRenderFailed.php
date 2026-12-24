<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Soubor verze dokumentu v PDF nebo jiném formátu (`format`, #2287) nevznikl ani po všech pokusech (#2286, vzor
 * `quote.pdf_render_failed`): trvalá stopa pro ruční ověření, na verzi a formát nejvýš jedna. Nese počet pokusů a druh
 * výjimky, ne její text ({@see BelongsToPaper}).
 */
final class PaperPdfRenderFailed implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToPaper;

    /** 2: přibyl `format`. */
    public function version(): int
    {
        return 2;
    }

    public function name(): string
    {
        return 'paper.pdf_render_failed';
    }

    public function payload(): array
    {
        return [...self::owner(), 'number' => Field::integer(), 'attempts' => Field::integer(), 'exception' => Field::code(), 'format' => Field::code()];
    }
}
