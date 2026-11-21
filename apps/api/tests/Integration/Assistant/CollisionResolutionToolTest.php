<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Návrh řešení srážky dvou zákazníků (#352, rozhodnutí orchestrátora 22. 11. 2026, D1 a D7), šev nástroje Hlídače:
 * model volí, kdo čas dostane a co nabídnout druhému, kód složí kartu a pořadí kroků a po souhlasu řemeslníka
 * exekutor provede přesně ty kroky. Zákaznice A podržela středu 11. 11. 9:00 dřív, zákazník B totéž po ní.
 *
 * | Situace | Karta | Po souhlasu |
 * |---|---|---|
 * | dvě podržení, B dostane jiný čas | řetěz: nový čas B, potvrzení A | A domluvená, B čeká na zákazníka v novém čase |
 * | dvě podržení, B bez jiného času | potvrzení A | A domluvená, B uvolněné jako prohraná srážka |
 * | A je nabídka řemeslníka, B podržení bez jiného času | uvolnění B jako prohrané srážky | A dál čeká na zákaznici, B uvolněné |
 * | nesrážka, stejné ID, jméno místo ID, nabízený čas drží A, chybí důvod | žádná, chyba pro model | — |
 * | povolená oblast termínů | brána vždy navrhne | — |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

const COLLISION_B_PHONE = '602111222';

beforeEach(function () {
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->a = Appointments::scene();
    $this->b = $this->a->otherCustomer(COLLISION_B_PHONE);
    $this->contested = Appointments::slot('2026-11-11 09:00');
    $this->roomB = HoldTurns::room($this->b);
});

/** Volání nástroje v myšlení nad místností zákazníka B. */
function resolveCollision(object $test, array $input): Deferral|ToolOutcome
{
    $turn = new AssistantTurn((string) Str::uuid7(), $test->a->company->id, AssistantMode::Watcher, RoomTurnSubject::NAME, $test->roomB, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $call = new ToolCall('call_resolve', ProposeCollisionResolutionTool::NAME, json_encode($input, JSON_THROW_ON_ERROR));

    return app(ProposeCollisionResolutionTool::class)->defer($call, new ToolRun($turn, "turn:{$turn->id}:1:0", Actor::assistant($turn->companyId)));
}

/** Karta z návrhu jako ji založí brána, schválená řemeslníkem, a vyřízená exekutorem. */
function approveResolution(object $test, Deferral $deferral): string
{
    $company = $test->a->company;
    $approval = Proposals::id(Proposals::raise($company, 'approval', ['text' => $deferral->summary, 'command' => ['type' => $deferral->command->name, 'input' => $deferral->command->input]], $test->roomB));
    Proposals::answer($company, $test->a->workerId, $approval, ['decision' => 'approve']);
    foreach (range(1, 4) as $ignored) {
        app(EventConsumers::class)->run();
    }

    return $approval;
}

function stepNames(Deferral $deferral): array
{
    return $deferral->command->name === ChainCommand::NAME
        ? array_column($deferral->command->input['steps'], 'type')
        : [$deferral->command->name];
}

it('dvě podržení a druhému jiný čas: nejdřív nový čas B, pak potvrzení A, a po souhlasu přesně to', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $friday = Appointments::slot('2026-11-13 10:00');

    $deferral = resolveCollision($this, [
        'appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Dvořák má volno i v pátek.',
        'other_time' => [IsoTimeRange::toFieldsIn($friday, Timezone::fromName('Europe/Prague'))],
    ]);

    expect($deferral)->toBeInstanceOf(Deferral::class)
        ->and(stepNames($deferral))->toBe(['propose_appointment_time', 'confirm_appointment'])
        ->and($deferral->summary)->toEndWith('Dvořák má volno i v pátek.');

    $proposal = approveResolution($this, $deferral);

    expect(Proposals::load($this->a->company, $proposal)->outcome?->value)->toBe('approved')
        ->and($this->a->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($this->b->load($second)->parts()[0]->start->equalTo($friday->start))->toBeTrue();
});

it('dvě podržení bez jiného času: jediný krok potvrdí A a B uvolní systém jako prohranou srážku', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);

    $deferral = resolveCollision($this, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    expect($deferral)->toBeInstanceOf(Deferral::class)
        ->and(stepNames($deferral))->toBe(['confirm_appointment']);

    approveResolution($this, $deferral);

    expect($this->a->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::Released);
});

it('vítěz je nabídka řemeslníka: bez jiného času se podržení B uvolní jako prohraná srážka a nabídka platí', function () {
    $offer = $this->a->held($this->a->tradesman(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);

    $deferral = resolveCollision($this, ['appointment_id' => $offer, 'other_appointment_id' => $second, 'reason' => 'Nabídku už má Nováková.']);
    expect($deferral)->toBeInstanceOf(Deferral::class)
        ->and(stepNames($deferral))->toBe(['release_lost_collision']);

    approveResolution($this, $deferral);

    expect($this->a->load($offer)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::Released);
});

it('řešení, které nejde, kartu nezaloží a model se dozví proč', function (Closure $input) {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $elsewhere = $this->b->held($this->b->customer(), Appointments::slot('2026-11-12 13:00'));

    $outcome = resolveCollision($this, $input($first, $second, $elsewhere, $this->contested));

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and($outcome->text)->toStartWith('Nic se nenavrhlo: ');
})->with([
    'termíny se nekryjí' => [fn (string $first, string $second, string $elsewhere) => ['appointment_id' => $first, 'other_appointment_id' => $elsewhere, 'reason' => 'Proto.']],
    'stejný termín' => [fn (string $first) => ['appointment_id' => $first, 'other_appointment_id' => $first, 'reason' => 'Proto.']],
    'jméno místo ID' => [fn (string $first) => ['appointment_id' => $first, 'other_appointment_id' => 'Dvořák', 'reason' => 'Proto.']],
    'nabízený čas drží A' => [fn (string $first, string $second, string $elsewhere, $contested) => [
        'appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Proto.',
        'other_time' => [IsoTimeRange::toFieldsIn($contested, Timezone::fromName('Europe/Prague'))],
    ]],
    'chybí důvod' => [fn (string $first, string $second) => ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => ' ']],
]);

it('řešení se bez řemeslníka neprovede ani s povolenou oblastí termínů: brána vždy navrhne', function () {
    GrantedAreas::install(true);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->a->company->id, AssistantMode::Watcher, RoomTurnSubject::NAME, $this->roomB, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    $decision = app(RiskPolicy::class)->decide(Actor::assistant($this->a->company->id), ProposeCollisionResolutionTool::class, $this->b->customerId);
    $ran = app(ProposeCollisionResolutionTool::class)->run(new ToolCall('call_resolve', ProposeCollisionResolutionTool::NAME, '{}'), new ToolRun($turn, 'key', Actor::assistant($turn->companyId)));

    expect($decision->verdict)->toBe(Verdict::Propose)
        ->and($ran->text)->toBe(ProposeCollisionResolutionTool::ONLY_PROPOSE);
});
