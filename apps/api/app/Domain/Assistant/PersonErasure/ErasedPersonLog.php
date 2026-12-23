<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Events\PersonErased;

/**
 * Po potvrzeném výmazu člověka (`person.erased`) zařadí smazání deníku parťáka ({@see EraseTurnLog}; #298, ADR 0040).
 * Deník maže retenční role jiným spojením, mimo transakci výmazu. Kdyby se mazal uvnitř ní, smazání by platilo, i když
 * se výmaz vrátí: zákazník by zůstal živý bez kurzoru místnosti a tah by začal od jeho první zprávy. Událost se zapisuje
 * v transakci výmazu, takže po vráceném výmazu není a po potvrzeném nechybí.
 *
 * Job jde do fronty v transakci konzumenta (fronta `database` je na stejném spojení): kurzor i job se zapíšou spolu.
 * Začíná od začátku logu, ať deník ztratí i člověk vymazaný dřív, než konzument poprvé běžel.
 */
final readonly class ErasedPersonLog implements Consumer
{
    public function name(): string
    {
        return 'assistant.erased_person_log';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(PersonErased::class)) {
            dispatch(new EraseTurnLog($event->companyId, $event->aggregateId));
        }
    }
}
