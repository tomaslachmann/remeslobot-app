<?php

namespace App\Domain\Papers\Pdf;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Papers\Events\PaperCreated;
use App\Domain\Papers\Events\PaperEdited;

/**
 * Každá nová verze dokumentu pošle k renderu PDF (#2286, vzor `RenderSentQuotes` z #2008). Job jde do fronty v transakci
 * konzumenta (fronta `database` je na stejném spojení), takže pád mezi nimi render neztratí. Znovu přehraná událost pošle
 * job znovu; ten hotový render i nahrazenou verzi přeskočí.
 */
final readonly class RenderWrittenPapers implements Consumer
{
    public function name(): string
    {
        return 'papers.render_written';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        $number = $event->payload['number'] ?? null;
        if (($event->is(PaperCreated::class) || $event->is(PaperEdited::class)) && is_int($number)) {
            dispatch(new RenderPaperPdf($event->companyId, $event->aggregateId, $number));
        }
    }
}
