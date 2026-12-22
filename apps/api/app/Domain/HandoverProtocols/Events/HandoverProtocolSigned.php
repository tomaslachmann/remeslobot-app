<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/**
 * Zákazník protokol podepsal a protokol je neměnný (#1951). Log nese vazbu na zakázku, soubor podpisu a jestli
 * protokol má výhrady, ne jejich text. Dokončení zakázky je vlastní událost `job.status_changed` v téže transakci.
 */
final class HandoverProtocolSigned implements TellsConversation, LinksAggregates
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

    public function toldFacts(array $events): array
    {
        return array_column(array_map(fn (StoredEvent $event): array => [$event->id, [
            'what' => 'handover_protocol_signed', 'handover_protocol_id' => $event->aggregateId,
            'job_id' => $event->payload['job_id'], 'has_reservations' => $event->payload['has_reservations'],
        ]], $events), 1, 0);
    }
}
