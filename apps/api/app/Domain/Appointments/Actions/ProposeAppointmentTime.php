<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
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
use App\Domain\Appointments\Lifecycle\Transition;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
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
 * aniž srážku viděl, a po přesunu ji už nic nezachytí (#1073, review #1081, kolo 2, L1). S `$chosenBy` čas vybral jiný
 * aktér, než který krok provádí (Bára v řešení srážky, řemeslník ho jen schválil): čas se ověří za toho, kdo ho vybral
 * ({@see OfferedTimes}), takže obsazení nebo nepřítomnost, která přibyla mezi kartou a souhlasem, krok odmítne (#1709).
 *
 * Patří do oblasti termínů ({@see InAppointmentsArea}; zakladatel 8. 12. 2026 k úkonům termínů z pokynu řemeslníka
 * včetně přesunu: „Vše do termínů (Doporučeno)“): s platnou dohodou kartu přesunu z jeho věty (`reschedule_appointment`,
 * #1601) i kartu přesunů kvůli jeho nepřítomnosti (#1611) hned schválí dohoda. Ostatní karty s tímto úkonem („Jiný čas“, řešení srážky) dohoda nevyřizuje, čekají na něj.
 */
final readonly class ProposeAppointmentTime implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion, HasTargets, InAppointmentsArea
{
    /** Přesun téhož domluveného termínu už čeká; jedná se o tom prvním. */
    public const string RESCHEDULE_PENDING = 'reschedule_pending';

    public const string COLLIDES = 'Ten čas mezitím drží jiný čekající termín řemeslníka, podržení zůstalo na původním čase.';

    /**
     * @param  list<TimeRange>  $during
     */
    public function __construct(
        public string $appointmentId,
        public array $during,
        public ?int $expectedVersion = null,
        public bool $clearOfPending = false,
        public ?string $chosenBy = null,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    public function jobId(): string
    {
        return AppointmentJob::ofAppointment($this->appointmentId);
    }

    /** Termín jen mění stav ve firmě; zprávu o něm zákazníkovi posílá jiný úkon. */
    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Týká se zakázky, ke které termín patří; čte ji ze záznamu termínu. */
    public function targets(): array
    {
        return [new Target(Job::ref($this->jobId()), Relation::Subject)];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $chooser = $this->chosenBy === null ? null : app(Parties::class)->named($this->chosenBy)
            ?? throw new Rejection('invalid_payload', 'Neznámý aktér, který čas vybral.');

        return self::proposeAs($context, $appointment, $party, Lifecycle::transition(Command::Propose, $appointment->state, $party->side($context->actor)), $this->during, $this->clearOfPending, chooser: $chooser);
    }

    /**
     * Nový čas termínu podle přechodu `$transition`, který volající vybral automatem: tahle akce za stranu aktéra,
     * {@see RescheduleForCustomer} za stranu zákazníka (#1605) a {@see RecordAgreedReschedule} pro přesun už domluvený mimo
     * aplikaci (#1913). Jediné místo zápisu jiného času i přesunu domluveného termínu. Čas už domluvený (`$alreadyAgreed`)
     * smí být i minulý, zpětný zápis jde ({@see OfferedTimes::agreed()}); nabízený čas musí být před sebou. Čas se ověří za
     * aktéra `$chooser`, který ho vybral, jinak za `$party`.
     *
     * @param  list<TimeRange>  $during
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public static function proposeAs(ActionContext $context, Appointment $appointment, Party $party, Transition $transition, array $during, bool $clearOfPending = false, bool $alreadyAgreed = false, ?Party $chooser = null): array
    {
        $proposer = $party->proposer() ?? throw new Rejection('not_a_party', 'Jiný čas navrhuje řemeslník nebo zákazník.');
        // Zapsaný původ podle toho, kdo čas vybral (#1615); stav je z přechodu.
        $proposer = $proposer->chosenBy($context->actor);
        $job = AggregateLookup::find(Job::class, $appointment->job_id);
        app(OpenJob::class)->require($job);
        $offered = app(OfferedTimes::class);
        $timeParty = $chooser ?? $party;
        [$times, $deadline] = $alreadyAgreed
            ? $offered->agreed($timeParty, $appointment->worker_user_id, $appointment->kind, $during, $appointment->ownTimeIds())
            : $offered->check($timeParty, $appointment->worker_user_id, $appointment->kind, $during, $appointment->ownTimeIds());

        if (! $transition->replacement) {
            AppointmentRecords::move($context, $appointment, $proposer, $times, $transition->to, $deadline);
            app(CollisionGuard::class)->require($party, $appointment);
            self::requireClear($appointment, $during, $clearOfPending);

            return ['appointment_id' => $appointment->id, 'state' => $appointment->state->value, 'version' => $appointment->version];
        }

        $pending = Appointment::pendingRescheduleOf($appointment->id)->value('id');
        if (is_string($pending)) {
            throw new Rejection(self::RESCHEDULE_PENDING, 'Přesun tohoto termínu už čeká na potvrzení.', ['appointment_id' => $pending]);
        }
        // Stav přesunu je z přechodu automatu, ne ze strany navrhujícího: parťák s povolením navrhuje
        // za řemeslníka, takže přesun čeká na zákazníka (review #348, kolo 2, B1).
        [$replacement] = AppointmentRecords::create($context, $job, $appointment->worker_user_id, $appointment->kind, $proposer, $transition->to, $times, $deadline, $appointment);
        app(CollisionGuard::class)->require($party, $replacement);
        self::requireClear($replacement, $during, $clearOfPending);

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
     * @param  list<TimeRange>  $during
     *
     * @throws Rejection
     */
    private static function requireClear(Appointment $appointment, array $during, bool $clearOfPending): void
    {
        if ($clearOfPending && app(LostHolds::class)->pendingAgainstAt($appointment, $during) !== []) {
            throw new Rejection('collides_with_pending', self::COLLIDES);
        }
    }
}
