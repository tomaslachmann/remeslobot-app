<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Appointments\Notices\ChangeNotices;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;

/**
 * O každé změně termínu od zákazníka dostane řemeslník oznámení (návrh `notice`, který pushne
 * #33; rozhodnutí zakladatele 4 v #27), stejně jako o termínu, který systém uvolnil, protože ho
 * zákazník nepotvrdil ani v prodloužené lhůtě (zakladatel 3. 11. 2026, bod 7). Která změna je zpráva pro řemeslníka a jakou
 * větou, říká {@see ChangeNotices} (stejně jako ve složce myšlení).
 * Klíč je odvozený z ID události, takže opakované zpracování druhé oznámení nezaloží.
 */
final readonly class TradesmanNotices implements Consumer
{
    public function __construct(
        private ConsumerActions $actions,
        private ChangeNotices $notices,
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
        $text = $this->notices->textOf($event);
        if ($text === null) {
            return;
        }

        $key = "appointment:{$event->aggregateId}:notice:{$event->id}";
        $this->actions->run(Actor::system($event->companyId), new RaiseProposal('notice', AppointmentSubject::NAME, $event->aggregateId, ['text' => $text], $key), $key);
    }
}
