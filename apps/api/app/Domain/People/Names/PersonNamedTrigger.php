<?php

namespace App\Domain\People\Names;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Events\PersonNamed;

/**
 * Člověk dostal jméno: tvary doplní job mimo zápis člověka (#458). Volání modelu nepatří do
 * transakce konzumenta a jeho selhání nesmí zápis člověka ani log zablokovat. Job jde do fronty
 * v transakci konzumenta (fronta `database` je na stejném spojení): kurzor i job se zapíšou spolu.
 */
final readonly class PersonNamedTrigger implements Consumer
{
    public function name(): string
    {
        return 'people.name_forms';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(PersonNamed::class)) {
            dispatch(new FillPersonNameForms($event->companyId, $event->aggregateId));
        }
    }
}
