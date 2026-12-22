<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;

/**
 * Zákazník protokol podepsal a protokol je neměnný (#1951). Log nese vazbu na zakázku, soubor podpisu a jestli
 * protokol má výhrady, ne jejich text. Dokončení zakázky je vlastní událost `job.status_changed` v téže transakci.
 */
final class HandoverProtocolSigned implements LinksAggregates, TellsConversation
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

    /** Úkon v aplikaci udělal řemeslník, ale podepsal zákazník: bez `signed_by` by fakta říkala, že podepsal řemeslník. */
    public function toldFacts(array $events): array
    {
        $facts = [];
        foreach ($events as $event) {
            /** @var array{job_id: string, has_reservations: bool} $payload */
            $payload = $event->payload;
            $facts[$event->id] = [
                'action' => 'handover_protocol_signed', 'protocol_id' => $event->aggregateId,
                'signed_by' => 'customer', 'job_id' => $payload['job_id'], 'has_reservations' => $payload['has_reservations'],
            ];
        }

        return $facts;
    }
}
