<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * PDF verze dokumentu nevzniklo ani po všech pokusech (#2286, vzor `quote.pdf_render_failed`): trvalá stopa pro ruční
 * ověření, na verzi nejvýš jedna. Nese počet pokusů a druh výjimky, ne její text ({@see BelongsToPaper}).
 */
final class PaperPdfRenderFailed implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToPaper;

    public function name(): string
    {
        return 'paper.pdf_render_failed';
    }

    public function payload(): array
    {
        return [...self::owner(), 'number' => Field::integer(), 'attempts' => Field::integer(), 'exception' => Field::code()];
    }
}
