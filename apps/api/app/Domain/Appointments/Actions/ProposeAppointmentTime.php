<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Appointments\Booking\CalendarFit;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Booking\OpenJob;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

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
 * Čas, jehož potvrzení by uvolnilo čekající podržení jiného zákazníka, parťák nenabídne
 * (`collides_with_hold`): srážku rozhodne řemeslník (review #348, kolo 3).
 */
final readonly class ProposeAppointmentTime implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion
{
    /**
     * @param  list<TimeRange>  $during
     */
    public function __construct(
        public string $appointmentId,
        public array $during,
        public ?int $expectedVersion = null,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $transition = Lifecycle::transition(Command::Propose, $appointment->state, $party->side($context->actor));
        $proposer = $party->proposer() ?? throw new Rejection('not_a_party', 'Jiný čas navrhuje řemeslník nebo zákazník.');
        $job = AggregateLookup::find(Job::class, $appointment->job_id);
        app(OpenJob::class)->require($job);
        $kind = app(AppointmentKinds::class)->of($appointment->kind);
        $times = AppointmentTimes::of($this->during, Company::current()->timezone);
        $kind->validate($times->ranges());
        $deadline = app(HoldDeadline::class)->after(CarbonImmutable::now());
        if ($party->offersFromCalendar()) {
            $except = array_values(array_filter([$appointment->id, $appointment->replaces_appointment_id]));
            app(CalendarFit::class)->check($appointment->worker_user_id, $kind, $times, $deadline, $except);
        }

        if (! $transition->replacement) {
            AppointmentRecords::move($context, $appointment, $proposer, $times, $transition->to, $deadline);
            $this->requireNoCollision($party, $appointment);

            return ['appointment_id' => $appointment->id, 'state' => $appointment->state->value, 'version' => $appointment->version];
        }

        $pending = Appointment::pendingRescheduleOf($appointment->id)->value('id');
        if (is_string($pending)) {
            throw new Rejection('reschedule_pending', 'Přesun tohoto termínu už čeká na potvrzení.', ['appointment_id' => $pending]);
        }
        // Stav přesunu je z přechodu automatu, ne ze strany navrhujícího: parťák s povolením navrhuje
        // za řemeslníka, takže přesun čeká na zákazníka (review #348, kolo 2, B1).
        $replacement = AppointmentRecords::create($context, $job, $appointment->worker_user_id, $appointment->kind, $proposer, $transition->to, $times, $deadline, $appointment);
        $this->requireNoCollision($party, $replacement);

        return [
            'appointment_id' => $replacement->id,
            'replaces_appointment_id' => $appointment->id,
            'state' => $replacement->state->value,
            'version' => $replacement->version,
        ];
    }

    /**
     * Nabídnutý čas čeká na zákazníka a jeho potvrzení uvolní podržení, která čas překrývají
     * ({@see LostHolds::of()}). Srážku dvou zákazníků parťák nerozhodne sám ani s povolením
     * (zakladatel 3. 11. 2026: „Navrhnout optimalni reseni a zeptat se jestli souhlasi nebo co
     * chce zmenit zase brat v potaz vse“), takže takový čas nenabídne; nabídka řemeslníka zůstává.
     * Čte se po zápisu částí pod zámkem pracovníka jako u podržení, odmítnutí zápis vrátí.
     *
     * @throws Rejection
     */
    private function requireNoCollision(Party $party, Appointment $offered): void
    {
        // TODO(#352): místo odmítnutí navrhnout řemeslníkovi řešení srážky; souhlasí, nebo ho změní.
        if (! $party->offersOverHolds() && app(LostHolds::class)->ifAgreed($offered) !== []) {
            throw new Rejection('collides_with_hold', 'Čas se kryje s jiným čekajícím podržením; srážku rozhodne řemeslník.');
        }
    }
}
