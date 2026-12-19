<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * PDF odeslané verze nabídky nevzniklo ani po všech pokusech (#2008, vzor `handover_protocol.pdf_render_failed`):
 * trvalá stopa pro ruční ověření. Nese jen vazby, počet pokusů a druh výjimky, ne její text ani obsah nabídky.
 * Na verzi je nejvýš jedna.
 */
final class QuotePdfRenderFailed implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.pdf_render_failed';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'revision_id' => Field::id(), 'attempts' => Field::integer(), 'exception' => Field::code()];
    }
}
