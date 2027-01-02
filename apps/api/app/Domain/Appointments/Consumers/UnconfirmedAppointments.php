<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Notices\AppointmentNoticeOnce;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Appointments\Notices\SkippedChangeNotice;
use App\Domain\Appointments\Releases\UnconfirmedRelease;
use App\Domain\Appointments\Releases\UnconfirmedReleasePermission;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;

/**
 * Zákazník nepotvrdil termín do lhůty: co dál, řekne dohoda o termínech (zakladatel 23. 12. 2026: „Bára sama podle
 * dohody (Doporučeno)“, #231). Rozhodne stejná brána jako u ostatních úkonů ({@see RiskPolicy::decideAction()}) pro
 * uvolnění ({@see ReleaseAppointment}) nad zakázkou termínu:
 * - dohoda uvolnění povolí → Bára termín uvolní a dá řemeslníkovi vědět;
 * - „zeptej se“, žádná dohoda nebo zákazník „mluvím jen já“ → otázka „Uvolnit, nebo ještě počkat?“, termín zůstává držený.
 *   Stejně se zeptá, když povolené uvolnění neprojde a termín dál čeká (dohodu právě odvolali).
 * - uvolňování vypnuté dohodou o činnosti ({@see UnconfirmedRelease}, #2540) → táž otázka, i když dohoda o termínech uvolnění povolí.
 * Kdo uvolnit nesmí teď, nesmí bez nové dohody ani po prodloužené lhůtě, proto karta říká, že termín zůstane držený (`stays_held`).
 *
 * Běží z logu, takže se po pádu nic neztratí: klíče jsou z ID události a oznámení se dožene i po pádu mezi uvolněním
 * a oznámením. Termín, který mezitím přestal čekat nebo se změnil (jiná verze), nechá být; uvolnění i otázka nesou
 * verzi termínu (review #185, N1).
 *
 * Srážku dvou zákazníků tu kód neřeší: řešení navrhne myšlení (`propose_collision_resolution`, #352, D1 a D3).
 */
final readonly class UnconfirmedAppointments implements Consumer
{
    /** Oznámení o uvolnění: `%1$s` je začátek termínu česky do věty, `%2$s` jméno zákazníka v závorce; ženský a mužský rod parťáka. */
    private const array RELEASED = [
        'Termín %1$s%2$s zákazník do lhůty nepotvrdil, tak jsem ho uvolnila.',
        'Termín %1$s%2$s zákazník do lhůty nepotvrdil, tak jsem ho uvolnil.',
    ];

    /** Nepotvrzený přesun domluveného termínu. */
    private const string ORIGINAL_STANDS = ' Původní termín platí dál.';

    public function __construct(
        private Actions $actions,
        private ConsumerActions $consumerActions,
        private UnconfirmedReleasePermission $permission,
        private AppointmentNoticeOnce $notices,
        private AssistantPersonas $personas,
        private EventLog $log,
    ) {}

    public function name(): string
    {
        return 'appointments.unconfirmed';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(AppointmentUnconfirmed::class)) {
            return;
        }
        if (! $this->released($event)) {
            $this->release($event);
        }
        if ($this->released($event)) {
            $this->tell($event);

            return;
        }
        $this->ask($event);
    }

    /**
     * Uvolnila termín `$appointmentId` Bára sama podle dohody, protože ho zákazník do lhůty nepotvrdil? Uvolnění od
     * řemeslníka, i na otázku po lhůtě, tohle není. Čte ve firmě z kontextu volajícího.
     */
    public function releasedByAgreement(string $appointmentId): bool
    {
        $unconfirmed = $this->log->latest(AppointmentUnconfirmed::class, $appointmentId);

        return $unconfirmed !== null && $this->released($unconfirmed);
    }

    /** Uvolní termín, když to dohody povolí ({@see UnconfirmedReleasePermission}). */
    private function release(StoredEvent $event): void
    {
        $appointment = $this->awaiting($event);
        $decision = $appointment === null ? null : $this->permission->of($appointment);
        if ($appointment === null || $decision === null) {
            return;
        }
        $release = new ReleaseAppointment($appointment->id, $appointment->version);
        $ceiling = VerdictCeiling::gate($decision->verdict, $release->customerId(), $decision->granted);
        $this->consumerActions->run(Actor::assistant($event->companyId)->under($ceiling), $release, self::releaseKey($event));
    }

    /** Termín dál čeká (dohoda uvolnění nepovolila, nebo uvolnění neprošlo): zeptá se řemeslníka. */
    private function ask(StoredEvent $event): void
    {
        $appointment = $this->awaiting($event);
        if ($appointment === null) {
            return;
        }
        $key = "appointment:{$appointment->id}:unconfirmed:{$event->id}";
        $question = ['kind' => 'appointment_unconfirmed', 'appointment_id' => $appointment->id, 'version' => $appointment->version, ...($this->permission->of($appointment) !== null ? [] : ['stays_held' => true])];
        $this->consumerActions->run(Actor::assistant($event->companyId), new RaiseProposal('question', AppointmentSubject::NAME, $appointment->id, $question, $key), $key);
    }

    /** Termín, který pořád čeká na zákazníka ve verzi z události; jinak `null`. */
    private function awaiting(StoredEvent $event): ?Appointment
    {
        $appointment = Appointment::query()->find($event->aggregateId);

        return $appointment?->state === AppointmentState::AwaitingCustomer && $appointment->version === ($event->payload['version'] ?? null) ? $appointment : null;
    }

    /** Uvolnila Bára termín kvůli téhle události (teď, nebo před pádem konzumenta)? */
    private function released(StoredEvent $event): bool
    {
        return $this->actions->completed(Actor::assistant($event->companyId), ReleaseAppointment::class, self::releaseKey($event)) !== null;
    }

    /** Klíč nese událost uvolnění, takže složka myšlení pozná, že to řemeslník už ví ({@see SkippedChangeNotice::notified()}). */
    private function tell(StoredEvent $event): void
    {
        $released = $this->log->latest(AppointmentReleased::class, $event->aggregateId);
        if ($released === null) {
            return;
        }
        $this->notices->raise($event->companyId, $event->aggregateId, SkippedChangeNotice::key($released), fn (NoticedAppointment $noticed): string => sprintf(
            $this->personas->of($event->companyId)->gender->pick(...self::RELEASED),
            $noticed->start,
            $noticed->customer === null ? '' : " ({$noticed->customer})",
        ).($noticed->reschedule ? self::ORIGINAL_STANDS : ''));
    }

    private static function releaseKey(StoredEvent $event): string
    {
        return "appointment:{$event->aggregateId}:release_unconfirmed:{$event->id}";
    }
}
