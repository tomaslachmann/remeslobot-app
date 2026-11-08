<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Appointments\Events\ChangeNotice;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * O každé změně termínu od zákazníka dostane řemeslník oznámení (návrh `notice`, který pushne
 * #33; rozhodnutí zakladatele 4 v #27), stejně jako o termínu, který systém uvolnil, protože ho
 * zákazník nepotvrdil ani v prodloužené lhůtě (zakladatel 3. 11. 2026, bod 7). Komu se oznamuje, říká modul aktéra, text typ události.
 * Klíč je odvozený z ID události, takže opakované zpracování druhé oznámení nezaloží.
 */
final readonly class TradesmanNotices implements Consumer
{
    public function __construct(
        private ConsumerActions $actions,
        private Parties $parties,
        private EventTypes $types,
        private AppointmentParts $parts,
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
        $text = $type instanceof ChangeNotice && $party?->notifiesTradesman() === true ? $type->noticeText($event->payload, $this->noticed($event->aggregateId)) : null;
        if ($text === null) {
            return;
        }

        $key = "appointment:{$event->aggregateId}:notice:{$event->id}";
        $this->actions->run(Actor::system($event->companyId), new RaiseProposal('notice', AppointmentSubject::NAME, $event->aggregateId, ['text' => $text], $key), $key);
    }

    private function noticed(string $appointmentId): ?NoticedAppointment
    {
        $timezone = Company::current()->timezone;
        $part = $this->parts->ofAppointments([$appointmentId], $timezone)[$appointmentId] ?? null;

        if ($part === null) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::parse($part['start']), CarbonImmutable::parse($part['end']));
        [$firstDay, $lastDay] = $timezone->localDays($during);

        return new NoticedAppointment($part['customer'], SpokenTime::on($during->start, $timezone).($firstDay->compare($lastDay) === 0 ? '' : ' a další dny'));
    }
}
