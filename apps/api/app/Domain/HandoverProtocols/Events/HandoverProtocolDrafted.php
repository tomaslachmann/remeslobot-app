<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Vznikl nepodepsaný předávací protokol u zakázky. Log nese jen vazbu a počet fotek ({@see BelongsToHandoverProtocol}). */
final class HandoverProtocolDrafted implements EventType, LinksAggregates
{
    use BelongsToHandoverProtocol;

    public function name(): string
    {
        return 'handover_protocol.drafted';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'photo_count' => Field::integer()];
    }
}
