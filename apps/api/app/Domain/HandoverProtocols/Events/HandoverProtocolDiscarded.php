<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Nepodepsaný protokol byl zahozen (smazán). Log nese jen vazbu na zakázku. */
final class HandoverProtocolDiscarded implements EventType, LinksAggregates
{
    use BelongsToHandoverProtocol;

    public function name(): string
    {
        return 'handover_protocol.discarded';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id()];
    }
}
