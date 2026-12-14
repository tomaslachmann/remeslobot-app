<?php

namespace App\Domain\Quotes\Pdf;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Quotes\Events\QuoteSent;

/**
 * Každá odeslaná verze nabídky pošle k renderu PDF (#2008, vzor `RenderSignedHandoverProtocols` z #1952). Render
 * jde mimo odeslání: akce `SendQuote` na něj nečeká a jeho selhání odeslání nezmění. Job jde do fronty v transakci
 * konzumenta (fronta `database` je na stejném spojení), takže pád mezi nimi render neztratí. Znovu přehraná událost
 * pošle job znovu; ten hotový render přeskočí. Přehrání od začátku vyrenderuje i dřívější odeslané verze (před pilotem
 * bez dat, jinak by šlo o backfill). Koncept událost `quote.sent` nemá, takže se nerenderuje.
 */
final readonly class RenderSentQuotes implements Consumer
{
    public function name(): string
    {
        return 'quotes.render_sent';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        $revisionId = $event->payload['revision_id'] ?? null;
        if ($event->is(QuoteSent::class) && is_string($revisionId)) {
            RenderQuotePdf::request($event->companyId, $revisionId);
        }
    }
}
