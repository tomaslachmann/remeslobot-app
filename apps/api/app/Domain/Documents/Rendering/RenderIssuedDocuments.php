<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Každý vystavený doklad pošle k renderu PDF (#1452), pro každý typ dokladu stejně. Job jde do fronty
 * v transakci konzumenta (fronta `database` je na stejném spojení), takže pád mezi nimi render neztratí
 * (vzor `ScanStoredFiles` v modulu Files). Znovu přehraná událost pošle job znovu; ten hotový render
 * přeskočí. Koncept událost `document.issued` nemá, takže se nerenderuje.
 */
final readonly class RenderIssuedDocuments implements Consumer
{
    public function name(): string
    {
        return 'documents.render_issued';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(DocumentIssued::class)) {
            dispatch(new RenderDocumentPdf($event->companyId, $event->aggregateId));
        }
    }
}
