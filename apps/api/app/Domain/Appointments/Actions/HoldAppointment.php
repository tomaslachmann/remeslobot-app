<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Appointments\Booking\CalendarFit;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Booking\OpenJob;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Založí termín k otevřené zakázce: parťák nebo zákazník podrží čas (čeká na řemeslníka),
 * řemeslník nabídne čas (čeká na zákazníka). Lhůta na potvrzení je 12:00 dalšího pracovního
 * dne. Parťák a zákazník vybírají jen z kalendáře ({@see CalendarFit}); práci parťák v rozhovoru
 * se zákazníkem podrží jen s povolením oblasti (pevná hranice `AssistantSurveysOnly`, strop brány
 * #344). S povolením oblasti je podržení parťáka rovnou domluvený termín (CONTEXT: Podržení),
 * pokud nepřekrývá jiný čekající termín (podržení i nabídku); to čeká a srážku rozhodne řemeslník
 * otázkou.
 *
 * Čas, který drží jiný čekající termín, podržet jde (čekající se navzájem neblokují); událost
 * nese srážku a řemeslník dostane otázku s návrhem řešení. Čas domluveného termínu odmítne
 * databáze (`time_taken`).
 */
final readonly class HoldAppointment implements Action, ConcernsCustomer, ConfirmUntilGranted
{
    /**
     * @param  list<TimeRange>  $during  části termínu, u zaměření jedna
     */
    public function __construct(
        public string $jobId,
        public string $workerUserId,
        public AppointmentKind $kind,
        public array $during,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $party = app(Parties::class)->of($context->actor);
        $proposer = $party->proposer() ?? throw new Rejection('not_a_party', 'Termín zakládá řemeslník, zákazník nebo parťák.');
        $job = AggregateLookup::find(Job::class, $this->jobId);
        $party->authorize($context->actor, $job);
        app(OpenJob::class)->require($job);
        if (Membership::activeFor($this->workerUserId) === null) {
            throw (new ModelNotFoundException)->setModel(Membership::class, [$this->workerUserId]);
        }
        $kind = app(AppointmentKinds::class)->of($this->kind);
        $times = AppointmentTimes::of($this->during, Company::current()->timezone);
        $kind->validate($times->ranges());
        $deadline = app(HoldDeadline::class)->after(CarbonImmutable::now());
        if ($party->offersFromCalendar()) {
            app(CalendarFit::class)->check($this->workerUserId, $kind, $times, $deadline);
        }

        $appointment = AppointmentRecords::create($context, $job, $this->workerUserId, $this->kind, $proposer, $proposer->side()->other()->awaiting(), $times, $deadline);
        // Podržení je zároveň domluva, když aktér smí potvrdit i za stranu, na kterou termín čeká:
        // parťák s povolením oblasti drží čas za zákazníka a potvrzuje za řemeslníka (zakladatel
        // 3. 11. 2026 k PR #348: „Rovnou domluvený“). Řemeslník dostane zprávu z brány a může ho zrušit.
        // Jen když se nekryje s jiným čekajícím termínem pracovníka (podržení i nabídka řemeslníka):
        // srážku rozhodne řemeslník otázkou a dřívější čas dostane (#27, rozhodnutí 3; review #348,
        // kolo 2, B2, kolo 3, B1 a kolo 4, S1: událost nese srážku i s nabídkou, {@see CollisionGuard::collision()}).
        // Čte se po zápisu částí pod zámkem pracovníka, takže souběžný termín téhož času uvidí.
        // TODO(#352): místo otázky řemeslníkovi parťák navrhne řešení; řemeslník souhlasí, nebo ho změní.
        $side = $party->side($context->actor);
        if ($side?->awaiting() === $appointment->state && ! app(LostHolds::class)->collidesIfAgreed($appointment)) {
            AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Confirm, $appointment->state, $side));
        }

        return [
            'appointment_id' => $appointment->id,
            'state' => $appointment->state->value,
            'hold_expires_at' => $appointment->hold_expires_at?->toIso8601String(),
            'version' => $appointment->version,
        ];
    }
}
