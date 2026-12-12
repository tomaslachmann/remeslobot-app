<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Zákazník protokol podepsal a protokol je neměnný (#1951). Log nese vazbu na zakázku, soubor podpisu a jestli
 * protokol má výhrady, ne jejich text. Dokončení zakázky je vlastní událost `job.status_changed` v téže transakci.
 */
final class HandoverProtocolSigned implements EventType, LinksAggregates
{
    use BelongsToHandoverProtocol;

    public function name(): string
    {
        return 'handover_protocol.signed';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'signature_file_id' => Field::id(), 'has_reservations' => Field::boolean()];
    }
}
