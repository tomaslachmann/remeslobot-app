<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Booking\OpenJob;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Internal\AppointmentSpan;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Membership;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Support\Time\TimeRange;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Založí termín k otevřené zakázce: parťák nebo zákazník podrží čas (čeká na řemeslníka),
 * řemeslník nabídne čas (čeká na zákazníka). Lhůtu na potvrzení určuje {@see HoldDeadline}.
 * Parťák a zákazník vybírají jen z kalendáře ({@see OfferedTimes}). Bez povolení oblasti
 * v rozhovoru se zákazníkem čeká zaměření i práce na potvrzení řemeslníka (#444). Brána pustí
 * samotné podržení rovnou (třída rizika {@see RequestUntilGranted}).
 * S povolením oblasti je podržení parťáka rovnou domluvený termín (CONTEXT: Podržení),
 * pokud nepřekrývá jiný čekající termín (podržení i nabídku); to čeká a srážku rozhodne řemeslník
 * otázkou.
 *
 * Čas, který drží jiný čekající termín, podržet jde (čekající se navzájem neblokují); událost
 * nese srážku a řemeslník dostane otázku s návrhem řešení. Čas domluveného termínu odmítne
 * databáze (`time_taken`).
 *
 * S `$clearOfPending` neprojde ani řemeslníkovi čas, který drží jiný čekající termín (`collides_with_hold`,
 * {@see CollisionGuard::refuse()}): nabídka z věty řemeslníka (#1599) nesmí tiše přebít čekající žádost jiného
 * zákazníka (zakladatel 4. 12. 2026: „Odmítnout a zeptat (Doporučeno)“).
 *
 * Patří do oblasti termínů ({@see InAppointmentsArea}, #1613). Čeho se týká, říká dohodám sama ({@see HasTargets}).
 */
final readonly class HoldAppointment implements Action, ConcernsCustomer, ConcernsJob, HasTargets, InAppointmentsArea, RequestUntilGranted
{
    /**
     * @param  list<TimeRange>  $during  části termínu, u zaměření jedna
     */
    public function __construct(
        public string $jobId,
        public string $workerUserId,
        public AppointmentKind $kind,
        public array $during,
        public bool $clearOfPending = false,
        /** Zakázku vybral model a nikdo ji nepotvrdil: dohody na ní smí podržení jen zpřísnit ({@see Certainty::Within}, #2537). */
        public bool $jobProposed = false,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    public function jobId(): string
    {
        return $this->jobId;
    }

    /** Termín jen mění stav ve firmě; zprávu o něm zákazníkovi posílá jiný úkon. */
    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Týká se zakázky, ke které termín vzniká: dohody jejího zákazníka k ní patří přes ni. Navržená smí být i jiná jeho zakázka. */
    public function targets(): array
    {
        return [new Target(Job::ref($this->jobId), Relation::Subject), ...($this->jobProposed ? [new Target(Person::ref($this->customerId()), Relation::Subject, Certainty::Within)] : [])];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $party = app(Parties::class)->of($context->actor);
        $proposer = $party->proposer() ?? throw new Rejection('not_a_party', 'Termín zakládá řemeslník, zákazník nebo parťák.');
        // Zámek zákazníka a zakázky: souběžný výmaz zákazníka (#296) zakázku nejdřív uzavře a termín se odmítne.
        $job = JobCustomer::share($this->jobId);
        $party->authorize($context->actor, $job);
        app(OpenJob::class)->require($job);
        if (Membership::activeFor($this->workerUserId) === null) {
            throw (new ModelNotFoundException)->setModel(Membership::class, [$this->workerUserId]);
        }
        [$times, $deadline] = app(OfferedTimes::class)->check($party, $this->workerUserId, $this->kind, $this->during);

        // Stav podle strany, za kterou aktér navrhuje; zapsaný původ podle toho, kdo čas vybral (#1615).
        [$appointment, $collision] = AppointmentRecords::create($context, $job, $this->workerUserId, $this->kind, $proposer->chosenBy($context->actor), $proposer->side()->other()->awaiting(), $times, $deadline);
        if ($this->clearOfPending) {
            app(CollisionGuard::class)->refuse($appointment);
        }
        // Podržení je zároveň domluva, když aktér smí potvrdit i za stranu, na kterou termín čeká:
        // parťák s povolením oblasti drží čas za zákazníka a potvrzuje za řemeslníka (zakladatel
        // 3. 11. 2026 k PR #348: „Rovnou domluvený“). Řemeslník dostane zprávu z brány a může ho zrušit.
        // Stranu aktéra ověří jediný bod hranice v přechodu do domluveného (`AppointmentStates::apply`, #753).
        // Jen když se nekryje s jiným čekajícím termínem pracovníka (podržení i nabídka řemeslníka):
        // srážku rozhodne řemeslník podle návrhu řešení z myšlení (#352, D1; review #348,
        // kolo 2, B2, kolo 3, B1 a kolo 4, S1: událost nese srážku i s nabídkou, {@see CollisionGuard::collision()}).
        // Čte se po zápisu částí pod zámkem pracovníka, takže souběžný termín téhož času uvidí.
        $side = $party->side($context->actor);
        // Strop večera před termínem (#714) platí už pro čas sám, i když by byl rovnou domluvený (#1793), takže termín, který
        // srážka nechá čekat, ho splňuje bez další kontroly.
        if ($side?->awaiting() === $appointment->state && ! app(LostHolds::class)->collidesIfAgreed($appointment)) {
            AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Confirm, $appointment->state, $side));
        }

        return [
            'appointment_id' => $appointment->id,
            'state' => $appointment->state->value,
            'hold_expires_at' => $appointment->hold_expires_at?->toIso8601String(),
            'version' => $appointment->version,
            // Jiný čekající termín, o jehož srážce rozhodne řemeslník otázkou (`appointment.requested`).
            'collides_with_appointment_id' => $collision,
            // Čas pro krok v deníku za rovnou domluvený termín (`HeldAppointmentStep`, #1790), který vidí jen výsledek příkazu.
            ...AppointmentSpan::unix($times->ranges()),
        ];
    }
}
