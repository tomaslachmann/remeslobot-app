<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Timers\EndAppointment\EndAppointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\StepLog\DirectWrites\AgreedAppointment\AgreedAppointmentStep;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed\AppointmentConfirmedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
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

/** Termín `$appointmentId`, který čeká na zákazníka, zapíše `$actor` jako domluvený mimo aplikaci (u zakázky `$jobId`). */
function recordOfferedFor(Appointments $scene, Actor $actor, string $appointmentId, ?string $jobId = null): Result
{
    return CompanyActions::run($scene->company, new RecordAgreedAppointment($jobId ?? $scene->jobId, appointmentId: $appointmentId), 'test:record-offered:'.Str::uuid7(), $actor);
}

/** Konzumenti logu doběhnou (potvrzení, srážky, podněty). */
function drainAgreedConsumers(): void
{
    foreach (range(1, 3) as $run) {
        app(EventConsumers::class)->run();
    }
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
    drainAgreedConsumers();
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
    drainAgreedConsumers();

    expect($this->scene->load($id)->state)->toBe(AppointmentState::Cancelled)
        ->and(outgoingToCustomers($this->scene))->toBe([]);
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
        ->and($result->data['collides_with_appointment_id'] ?? null)->toBe($hold)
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

it('čas, který Bára zákazníkovi navrhla, řemeslník zapíše jako domluvený mimo aplikaci: potvrzení zastaví právě příznak', function () {
    // Bára s povolením oblasti navrhne jiný čas podržení: čeká na zákazníka a navrhla ho Bára (`proposed_by` je
    // `assistant`). Zapíše ho sám řemeslník, takže událost má aktéra `tradesman`: potvrzení by `CustomerConfirmations`
    // jinak poslal a zastaví ho jen příznak (zápis Bárou za řemeslníka má aktéra `assistant` a zastaví ho už ten).
    GrantedAreas::install(true, onlyFor: $this->scene->customerId);
    $id = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($this->scene->propose(GateCeiling::under($this->scene->assistant(), ProposeAppointmentTime::class, $this->scene->customerId), $id, Appointments::slot('2026-11-12 09:00')));
    expect($this->scene->load($id))->state->toBe(AppointmentState::AwaitingCustomer)->proposed_by->toBe(Proposer::Assistant);
    drainAgreedConsumers();
    $before = count(outgoingToCustomers($this->scene));

    Appointments::ok(recordOfferedFor($this->scene, $this->scene->tradesman(), $id));
    drainAgreedConsumers();

    expect($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(outgoingToCustomers($this->scene))->toHaveCount($before)
        ->and(array_column(outgoingToCustomers($this->scene), 'template'))->not->toContain('appointment_confirmed')
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(AgreedOutsideApp::class)->of($id)))->toBeTrue();
});

it('termín nabídnutý řemeslníkem, na který zákazník kývl po telefonu: týž termín domluvený, zákazníkovi nic, krok v deníku', function (Closure $actor) {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    drainAgreedConsumers();

    $result = Appointments::ok(recordOfferedFor($this->scene, $actor($this->scene), $id));
    drainAgreedConsumers();
    $appointment = $this->scene->load($id);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, CueSubject::COMPANY, $this->scene->company->id, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    expect($result->data['appointment_id'])->toBe($id)
        ->and($appointment->state)->toBe(AppointmentState::Agreed)
        // Čekání na zákazníka skončilo: připomínka ani otázka „uvolnit, nebo počkat?“ už nepřijdou.
        ->and($appointment->timer)->toBe(EndAppointment::NAME)
        ->and(agreedOutsideIds($this->scene))->toBe([$id])
        ->and($this->scene->events('appointment.agreed')[0]['payload']['agreed_outside_app'])->toBeTrue()
        ->and(outgoingToCustomers($this->scene))->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(AgreedAppointmentStep::class)->result($result, $turn)))->toBe([
            'change' => 'appointment_agreed',
            'period' => ['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00'],
        ]);
})->with($tradesmanSide);

it('nabídnutý termín jiné zakázky nebo firmy je 404, termín v jiném stavu se odmítne', function () {
    $other = $this->scene->otherCustomer();
    $foreign = $other->held($other->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $firm = Appointments::scene(phone: '603222333');
    $alien = $firm->held($firm->tradesman(), Appointments::slot('2026-11-12 09:00'));
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-13 09:00'));
    $agreed = $this->scene->agreed(Appointments::slot('2026-11-16 09:00'));

    expect(fn () => recordOfferedFor($this->scene, $this->scene->tradesman(), $foreign))->toThrow(ModelNotFoundException::class)
        ->and(fn () => recordOfferedFor($this->scene, $this->scene->tradesman(), $alien))->toThrow(ModelNotFoundException::class)
        ->and(recordOfferedFor($this->scene, $this->scene->tradesman(), $held)->rejectionCode('unknown'))->toBe('transition_not_allowed')
        ->and(recordOfferedFor($this->scene, $this->scene->tradesman(), $agreed)->rejectionCode('unknown'))->toBe('transition_not_allowed')
        ->and($this->scene->load($held)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($other->load($foreign)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('vstup je buď nový čas, nebo nabídnutý termín: obojí ani nic neprojde', function (Closure $action) {
    expect(CompanyActions::run($this->scene->company, $action($this->scene), 'test:record-shape:'.Str::uuid7(), $this->scene->tradesman())->rejectionCode('unknown'))
        ->toBe(RecordAgreedAppointment::TIME_OR_OFFERED);
})->with([
    'nic' => [fn (Appointments $scene) => new RecordAgreedAppointment($scene->jobId)],
    'druh bez času' => [fn (Appointments $scene) => new RecordAgreedAppointment($scene->jobId, AppointmentKind::Survey)],
    'čas i termín' => [fn (Appointments $scene) => new RecordAgreedAppointment($scene->jobId, AppointmentKind::Survey, [Appointments::slot('2026-11-11 09:00')], (string) Str::uuid7())],
]);

it('myšlení potvrzení termínu domluveného mimo aplikaci šablonou nepošle', function () {
    GrantedAreas::install(true, onlyType: AppointmentsArea::class);
    $id = Appointments::id(recordAgreedFor($this->scene, $this->scene->tradesman(), Appointments::slot('2026-11-11 09:00')));
    drainAgreedConsumers();
    $company = $this->scene->company;
    $room = (string) CompanyContext::run($company->id, fn () => RoomCustomer::roomIdOfPerson($this->scene->customerId));
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => AppointmentConfirmedTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $id]]], id: 'call_offer'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(AppointmentConfirmedOffer::OUTSIDE_APP, $id))
        ->and(outgoingToCustomers($this->scene))->toBe([]);
});

// Zakladatel 11. 12. 2026 (#1601, review #1920 S3): „Ano, zpětný zápis má jít (Doporučeno)“; minulý čas se odmítá
// jen u nabídky a přesunu, které čas zákazníkovi teprve nabízejí.
it('proběhlý termín řemeslník zapíše zpětně jako domluvený; nabídka ani přesun na minulý čas neprojdou', function (Closure $actor) {
    $past = Appointments::slot('2026-11-06 09:00');
    $agreed = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $recorded = Appointments::ok(recordAgreedFor($this->scene, $actor($this->scene), $past));

    expect($this->scene->load(Appointments::id($recorded))->state)->toBe(AppointmentState::Agreed)
        ->and($this->scene->hold($actor($this->scene), Appointments::slot('2026-11-05 09:00'))->rejectionCode('unknown'))->toBe(OfferedTimes::PASSED)
        ->and($this->scene->propose($actor($this->scene), $agreed, Appointments::slot('2026-11-05 09:00'))->rejectionCode('unknown'))->toBe(OfferedTimes::PASSED)
        ->and($this->scene->load($agreed)->state)->toBe(AppointmentState::Agreed);
})->with($tradesmanSide);
