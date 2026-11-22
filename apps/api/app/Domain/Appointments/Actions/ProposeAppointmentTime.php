<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Booking\CalendarFit;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Booking\OpenJob;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Jobs\Job;
use App\Support\Time\TimeRange;

/**
 * Strana navrhne jiný čas; termín pak čeká na druhou stranu s novou lhůtou. Čekající termín
 * dostane nový čas. Domluvený termín zůstane domluvený a nový čas je nový termín (přesun), který
 * ho nahradí, až ho druhá strana potvrdí (rozhodnutí zakladatele 4 a 5). Druhý přesun téhož
 * termínu, dokud první čeká, je `reschedule_pending`: jedná se o tom prvním.
 *
 * Za kterou stranu aktér navrhuje, říká jeho modul strany: parťák s povolením oblasti termínů
 * navrhne jiný čas sám za řemeslníka a termín pak čeká na zákazníka (zakladatel 3. 11. 2026 k PR
 * #348: „proste idealni asistent“). Čas vybírá z volných oken kalendáře ({@see CalendarFit}, #26);
 * jak ho vybrat podle dojezdu a ostatních zakázek, řeší {@see AlternativeSlots} (TODO(#143)).
 * Čas, který se kryje s jiným čekajícím termínem pracovníka (podržení i nabídka řemeslníka), parťák
 * nenabídne ({@see CollisionGuard}, `collides_with_hold`): srážku rozhodne řemeslník (review #348, kolo 3).
 * S `$clearOfPending` neprojde ani řemeslníkovi (`collides_with_pending`): čas z karty „Jiný čas“ potvrdil,
 * aniž srážku viděl, a po přesunu ji už nic nezachytí (#1073, review #1081, kolo 2, L1).
 */
final readonly class ProposeAppointmentTime implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion
{
    public const string COLLIDES = 'Ten čas mezitím drží jiný čekající termín řemeslníka, podržení zůstalo na původním čase. Navrhni řemeslníkovi jiný čas.';

    /**
     * @param  list<TimeRange>  $during
     */
    public function __construct(
        public string $appointmentId,
        public array $during,
        public ?int $expectedVersion = null,
        public bool $clearOfPending = false,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    public function jobId(): string
    {
        return AppointmentJob::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $transition = Lifecycle::transition(Command::Propose, $appointment->state, $party->side($context->actor));
        $proposer = $party->proposer() ?? throw new Rejection('not_a_party', 'Jiný čas navrhuje řemeslník nebo zákazník.');
        $job = AggregateLookup::find(Job::class, $appointment->job_id);
        app(OpenJob::class)->require($job);
        [$times, $deadline] = app(OfferedTimes::class)->check($party, $appointment->worker_user_id, $appointment->kind, $this->during, $appointment->ownTimeIds());

        if (! $transition->replacement) {
            AppointmentRecords::move($context, $appointment, $proposer, $times, $transition->to, $deadline);
            app(CollisionGuard::class)->require($party, $appointment);
            $this->requireClear($appointment);

            return ['appointment_id' => $appointment->id, 'state' => $appointment->state->value, 'version' => $appointment->version];
        }

        $pending = Appointment::pendingRescheduleOf($appointment->id)->value('id');
        if (is_string($pending)) {
            throw new Rejection('reschedule_pending', 'Přesun tohoto termínu už čeká na potvrzení.', ['appointment_id' => $pending]);
        }
        // Stav přesunu je z přechodu automatu, ne ze strany navrhujícího: parťák s povolením navrhuje
        // za řemeslníka, takže přesun čeká na zákazníka (review #348, kolo 2, B1).
        [$replacement] = AppointmentRecords::create($context, $job, $appointment->worker_user_id, $appointment->kind, $proposer, $transition->to, $times, $deadline, $appointment);
        app(CollisionGuard::class)->require($party, $replacement);
        $this->requireClear($replacement);

        return [
            'appointment_id' => $replacement->id,
            'replaces_appointment_id' => $appointment->id,
            'state' => $replacement->state->value,
            'version' => $replacement->version,
        ];
    }

    /**
     * Čte se pod zámkem pracovníka, po zápisu částí termínu (jako {@see CollisionGuard}).
     *
     * @throws Rejection
     */
    private function requireClear(Appointment $appointment): void
    {
        if ($this->clearOfPending && app(LostHolds::class)->pendingAgainstAt($appointment, $this->during) !== []) {
            throw new Rejection('collides_with_pending', self::COLLIDES);
        }
    }
}
