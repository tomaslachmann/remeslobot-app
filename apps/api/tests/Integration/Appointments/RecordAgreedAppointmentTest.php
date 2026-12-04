<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Consumers\CustomerConfirmations;
use App\Domain\Appointments\Proposer;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\AgreedAppointment\AgreedAppointmentStep;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Tabulka chování #1598 (termín domluvený mimo aplikaci, návrh ke schválení zakladatelem): řemeslník, nebo Bára na
 * jeho výslovný pokyn, zapíše termín rovnou jako domluvený a zákazník nic nedostane. Každý řádek jde přes
 * `Actions::run` (šev `Appointments`); konzumenti logu běží skutečně, proto bez obalující transakce.
 * „Teď“ je pondělí 9. 11. 2026 10:00. Konzument potvrzení začíná od nasazení, proto první běh ještě před scénou.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    app(EventConsumers::class)->run();
    $this->scene = Appointments::scene();
});

afterEach(fn () => Outbound::resetClock());

/** @param list<TimeRange>|TimeRange $during */
function recordAgreedFor(Appointments $scene, Actor $actor, TimeRange|array $during, AppointmentKind $kind = AppointmentKind::Survey): Result
{
    return CompanyActions::run($scene->company, new RecordAgreedAppointment($scene->jobId, $kind, is_array($during) ? $during : [$during]), 'test:record-agreed:'.Str::uuid7(), $actor);
}

/** @return list<string> ID termínů firmy scény */
function agreedOutsideIds(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Appointment::query()->orderBy('created_at')->pluck('id')->all()));
}

/** @return list<RoomMessage> odchozí zprávy firmy scény */
function outgoingToCustomers(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(RoomMessage::query()->where('direction', MessageDirection::Outbound)->get()->all()));
}

$tradesmanSide = [
    'řemeslník' => [fn (Appointments $scene) => $scene->tradesman()],
    'Bára na pokyn řemeslníka' => [fn (Appointments $scene) => $scene->assistantFor()],
];

it('řemeslník zapíše domluvený termín na volný čas: domluvený, zákazníkovi nic', function (Closure $actor) {
    $result = Appointments::ok(recordAgreedFor($this->scene, $actor($this->scene), Appointments::slot('2026-11-11 09:00')));
    foreach (range(1, 3) as $run) {
        app(EventConsumers::class)->run();
    }
    $appointment = $this->scene->load(Appointments::id($result));
    $agreed = $this->scene->events('appointment.agreed');

    expect($result->data['state'])->toBe('agreed')
        ->and($appointment->state)->toBe(AppointmentState::Agreed)
        ->and($appointment->proposed_by)->toBe(Proposer::Tradesman)
        ->and($appointment->worker_user_id)->toBe($this->scene->workerId)
        ->and(array_column($this->scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.agreed'])
        ->and($agreed[0]['payload'])->toBe(['job_id' => $this->scene->jobId, 'agreed_outside_app' => true, 'superseded_appointment_id' => null])
        ->and(outgoingToCustomers($this->scene))->toBe([])
        // Krok zákazníka to není, řemeslník o vlastním zápisu oznámení nedostane.
        ->and($this->scene->changeTexts())->toBe([]);
})->with($tradesmanSide);

it('zápis práce na víc dní nese v kroku deníku čas od začátku prvního do konce posledního dne', function () {
    $days = [Appointments::slot('2026-11-11 08:00', 480), Appointments::slot('2026-11-12 08:00', 480)];
    $result = Appointments::ok(recordAgreedFor($this->scene, $this->scene->assistantFor(), $days, AppointmentKind::Work));
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, CueSubject::COMPANY, $this->scene->company->id, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    expect(CompanyContext::run($this->scene->company->id, fn () => app(AgreedAppointmentStep::class)->result($result, $turn)))->toBe([
        'change' => 'appointment_agreed',
        'period' => ['starts_at' => '2026-11-11T08:00:00+01:00', 'ends_at' => '2026-11-12T16:00:00+01:00'],
    ]);
});

it('zapsaný termín jde vrátit: řemeslník ho zruší', function () {
    $id = Appointments::id(recordAgreedFor($this->scene, $this->scene->assistantFor(), Appointments::slot('2026-11-11 09:00')));

    Appointments::ok($this->scene->cancel($this->scene->tradesman(), $id));

    expect($this->scene->load($id)->state)->toBe(AppointmentState::Cancelled);
});

it('čas koliduje s domluveným termínem: odmítnuto time_taken, nic se nezapíše', function (Closure $actor) {
    $other = $this->scene->otherCustomer();
    $taken = $other->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = recordAgreedFor($this->scene, $actor($this->scene), Appointments::slot('2026-11-11 09:30'));

    expect($result->rejectionCode('unknown'))->toBe('time_taken')
        ->and(agreedOutsideIds($this->scene))->toBe([$taken]);
})->with($tradesmanSide);

it('čas koliduje s čekajícím podržením jiného zákazníka: odmítnuto collides_with_hold, podržení čeká dál', function (Closure $actor) {
    $other = $this->scene->otherCustomer();
    $hold = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = recordAgreedFor($this->scene, $actor($this->scene), Appointments::slot('2026-11-11 09:30'));
    app(EventConsumers::class)->run();

    expect($result->rejectionCode('unknown'))->toBe('collides_with_hold')
        ->and(agreedOutsideIds($this->scene))->toBe([$hold])
        ->and($this->scene->load($hold)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(array_column($this->scene->events(), 'type'))->toBe(['appointment.requested']);
})->with($tradesmanSide);

it('aktér na straně zákazníka termín jako domluvený nezapíše', function (Closure $actor, string $code) {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId);

    $result = recordAgreedFor($this->scene, $actor($this->scene), Appointments::slot('2026-11-11 09:00'));

    expect($result->rejectionCode('unknown'))->toBe($code)
        ->and(agreedOutsideIds($this->scene))->toBe([])
        ->and($this->scene->events())->toBe([]);
})->with([
    'zákazník přes odkaz' => [fn (Appointments $scene) => $scene->customer(), 'forbidden_for_customer'],
    'Bára u zákazníka' => [fn (Appointments $scene) => $scene->assistant(), 'forbidden_for_customer'],
    'Bára u zákazníka s povolením oblasti' => [fn (Appointments $scene) => GateCeiling::under($scene->assistant(), RecordAgreedAppointment::class, $scene->customerId), 'forbidden_for_customer'],
    'systém' => [fn (Appointments $scene) => $scene->system(), RecordAgreedAppointment::TRADESMAN_ONLY],
]);

it('potvrzení zákazníkovi zastaví právě příznak domluvy mimo aplikaci', function () {
    // Termín, kterému by potvrzení jinak patřilo: podržela ho Bára a potvrdil řemeslník (konzument zatím neběžel).
    $id = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-12 11:00'));
    Appointments::ok($this->scene->confirm($this->scene->tradesman(), $id));
    $agreed = CompanyContext::run($this->scene->company->id, fn () => StoredEvent::fromRow(DB::table('domain_events')->where('type', 'appointment.agreed')->sole(), app(EventTypes::class)));
    $outside = new StoredEvent($agreed->id, $agreed->companyId, $agreed->seq, $agreed->type, $agreed->version, $agreed->aggregateType, $agreed->aggregateId, $agreed->actorKind, $agreed->actorId, $agreed->causationId, $agreed->occurredAt, $agreed->localDate, [...$agreed->payload, 'agreed_outside_app' => true]);
    $confirmations = fn () => array_column(outgoingToCustomers($this->scene), 'template');

    CompanyContext::run($this->scene->company->id, fn () => app(CustomerConfirmations::class)->handle($outside));
    expect($confirmations())->toBe([]);

    CompanyContext::run($this->scene->company->id, fn () => app(CustomerConfirmations::class)->handle($agreed));
    expect($confirmations())->toBe(['appointment_confirmed']);
});
