<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * PDF podepsaného předávacího protokolu nevzniklo ani po všech pokusech (#1952, vzor `document.pdf_render_failed`
 * z #1452): trvalá stopa pro ruční ověření. Nese jen vazbu, počet pokusů a druh výjimky, ne její text ani obsah
 * protokolu. Na protokol je nejvýš jedna.
 */
final class HandoverProtocolPdfRenderFailed implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToHandoverProtocol;

    public function name(): string
    {
        return 'handover_protocol.pdf_render_failed';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'attempts' => Field::integer(), 'exception' => Field::code()];
    }
}
