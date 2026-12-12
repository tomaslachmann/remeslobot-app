<?php

namespace App\Domain\HandoverProtocols\Pdf;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\HandoverProtocols\Events\HandoverProtocolSigned;

/**
 * Každý podepsaný předávací protokol pošle k renderu PDF (#1952, vzor `RenderIssuedDocuments` z #1452). Job jde
 * do fronty v transakci konzumenta (fronta `database` je na stejném spojení), takže pád mezi nimi render neztratí.
 * Znovu přehraná událost pošle job znovu; ten hotový render přeskočí. Nepodepsaný protokol událost
 * `handover_protocol.signed` nemá, takže se nerenderuje.
 */
final readonly class RenderSignedHandoverProtocols implements Consumer
{
    public function name(): string
    {
        return 'handover_protocols.render_signed';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(HandoverProtocolSigned::class)) {
            RenderHandoverPdf::request($event->companyId, $event->aggregateId);
        }
    }
}
