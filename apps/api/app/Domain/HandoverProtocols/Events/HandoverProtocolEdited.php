<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;

/**
 * Nepodepsaný protokol se změnil. Payload nese jen kódy změněných částí ({@see EditHandoverProtocol::FIELDS})
 * a počet fotek po změně, ne jejich obsah.
 */
final class HandoverProtocolEdited implements EventType, LinksAggregates
{
    use BelongsToHandoverProtocol;

    public function name(): string
    {
        return 'handover_protocol.edited';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'fields' => Field::subsetOf(...EditHandoverProtocol::FIELDS), 'photo_count' => Field::integer()];
    }
}
