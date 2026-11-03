<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Events\ChangeNotice;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;

/**
 * O každé změně termínu od zákazníka dostane řemeslník oznámení (návrh `notice`, který pushne
 * #33; rozhodnutí zakladatele 4 v #27). Komu se oznamuje, říká modul aktéra, text typ události.
 * Klíč je odvozený z ID události, takže opakované zpracování druhé oznámení nezaloží.
 */
final readonly class TradesmanNotices implements Consumer
{
    public function __construct(
        private RaisedProposals $proposals,
        private Parties $parties,
        private EventTypes $types,
    ) {}

    public function name(): string
    {
        return 'appointments.tradesman_notices';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        $type = $this->types->named($event->type);
        $party = $this->parties->named($event->actorKind);
        $text = $type instanceof ChangeNotice && $party?->notifiesTradesman() === true ? $type->noticeText($event->payload) : null;
        if ($text === null) {
            return;
        }

        $this->proposals->raise(Actor::system($event->companyId), new RaiseProposal(
            'notice', AppointmentSubject::NAME, $event->aggregateId, ['text' => $text], "appointment:{$event->aggregateId}:notice:{$event->id}",
        ));
    }
}
