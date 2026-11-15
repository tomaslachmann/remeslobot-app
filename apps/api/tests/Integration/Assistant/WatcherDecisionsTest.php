<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionToolOutcome;
use App\Domain\Assistant\Modes\Watcher\Decisions\Events\DecisionRecorded;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Events\Schema\ForbiddenFields;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

/*
 * Tabulka testů #224 (schválil zakladatel 5. 11. 2026), řádky o nástrojích `revisit_at` a `stay_silent`
 * (#1092): rozhodnutí myslícího tahu je jedno, zapisuje ho akce a podnět `revisit` vzniká jen pro subjekt
 * téže firmy. Model je fake, nástroje se volají přímo; start tahu z podnětů přinese #1093, konec tahu
 * a záloha schématem #1094. „Teď“ je pondělí 9. 11. 2026 10:00 (pásmo firmy +01:00).
 */

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

/** Tah Hlídače nad místností `$roomId` firmy `$company`. */
function watcherTurn(Company $company, string $roomId): AssistantTurn
{
    return new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Watcher, RoomTurnSubject::NAME, $roomId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
}

/** Volání nástroje `$tool` s `$input` v tahu `$turn` za firmu `$as`. */
function callDecision(object $tool, array $input, AssistantTurn $turn, ?Company $as = null, ?string $key = null): ToolOutcome
{
    $call = new ToolCall('call_decision', $tool->name(), json_encode($input, JSON_THROW_ON_ERROR));

    return $tool->run($call, new ToolRun($turn, $key ?? "turn:{$turn->id}:1:0", Actor::assistant($as?->id ?? $turn->companyId)));
}

/** @return list<AssistantDecision> */
function decisionsOf(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(AssistantDecision::query()->get()->all()));
}

/** @return list<AssistantCue> */
function revisitCuesOf(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(AssistantCue::query()->where('kind', CueKind::Revisit)->get()->all()));
}

it('revisit_at(zítra 9:00): podnět revisit na zítřek 9:00 v pásmu firmy a rozhodnutí revisit', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    $turn = watcherTurn($a, $room);

    $outcome = callDecision(app(RevisitAtTool::class), ['when' => '2026-11-10T09:00:00+01:00', 'reason' => 'waiting_for_customer'], $turn);
    $decisions = decisionsOf($a);
    $cues = revisitCuesOf($a);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toBe(RevisitAtTool::RECORDED)
        ->and($outcome->endsTurn)->toBeTrue()
        ->and($decisions)->toHaveCount(1)
        ->and($decisions[0]->only(['turn_id', 'subject_type', 'subject_id', 'kind', 'reason', 'note', 'step_id', 'proposal_id']))->toBe([
            'turn_id' => $turn->id, 'subject_type' => 'room', 'subject_id' => $room, 'kind' => DecisionKind::Revisit,
            'reason' => DecisionReason::WaitingForCustomer, 'note' => null, 'step_id' => null, 'proposal_id' => null,
        ])
        ->and($decisions[0]->revisit_at->equalTo(CarbonImmutable::parse('2026-11-10 08:00:00 UTC')))->toBeTrue()
        ->and((string) $decisions[0]->local_date)->toStartWith('2026-11-10')
        ->and($cues)->toHaveCount(1)
        ->and($cues[0]->only(['subject_type', 'subject_id', 'source_ref', 'status', 'turn_id']))->toBe([
            'subject_type' => 'room', 'subject_id' => $room, 'source_ref' => $turn->id, 'status' => CueStatus::Pending, 'turn_id' => null,
        ])
        ->and($cues[0]->due_at->equalTo($decisions[0]->revisit_at))->toBeTrue()
        ->and((string) $cues[0]->local_date)->toStartWith('2026-11-10');
});

it('revisit_at obnovený po pádu tahu pod stejným klíčem zapíše jedno rozhodnutí a jeden podnět, i když čas mezitím uplynul', function () {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);
    $input = ['when' => '2026-11-09T10:30:00+01:00', 'reason' => 'nothing_new'];

    callDecision(app(RevisitAtTool::class), $input, $turn);
    $this->travelTo(Appointments::at('2026-11-09 12:00'));
    $again = callDecision(app(RevisitAtTool::class), $input, $turn);

    expect($again->text)->toBe(RevisitAtTool::RECORDED)
        ->and(decisionsOf($a))->toHaveCount(1)
        ->and(revisitCuesOf($a))->toHaveCount(1);
});

it('stay_silent(waiting_for_customer): rozhodnutí silent, žádný podnět, žádný krok v deníku, žádná zpráva', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    $turn = watcherTurn($a, $room);

    $outcome = callDecision(app(StaySilentTool::class), ['reason' => 'waiting_for_customer'], $turn);
    $decisions = decisionsOf($a);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toBe(StaySilentTool::SILENT)
        ->and($outcome->endsTurn)->toBeTrue()
        ->and($decisions)->toHaveCount(1)
        ->and($decisions[0]->only(['turn_id', 'subject_id', 'kind', 'reason', 'revisit_at']))->toBe([
            'turn_id' => $turn->id, 'subject_id' => $room, 'kind' => DecisionKind::Silent, 'reason' => DecisionReason::WaitingForCustomer, 'revisit_at' => null,
        ])
        ->and((string) $decisions[0]->local_date)->toStartWith('2026-11-09')
        ->and(revisitCuesOf($a))->toBe([])
        ->and(CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->count()))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('direction', 'outbound')->count()))->toBe(0);
});

it('revisit_at nad subjektem jiné firmy: odmítnuto, rozhodnutí ani podnět nevzniknou v žádné z firem', function () {
    [$a, $b] = Companies::two();
    $roomOfA = (string) Rooms::sms($a, '+420777123456')->roomId;
    $forged = watcherTurn($b, $roomOfA);

    $outcome = callDecision(app(RevisitAtTool::class), ['when' => '2026-11-10T09:00:00+01:00', 'reason' => 'other'], $forged);
    $silent = callDecision(app(StaySilentTool::class), ['reason' => 'other'], watcherTurn($b, $roomOfA));

    expect($outcome->isError)->toBeTrue()
        ->and($silent->isError)->toBeTrue()
        ->and(decisionsOf($a))->toBe([])
        ->and(decisionsOf($b))->toBe([])
        ->and(revisitCuesOf($a))->toBe([])
        ->and(revisitCuesOf($b))->toBe([]);
});

it('tah má nejvýš jedno rozhodnutí: druhé volání nic nezapíše a nezaloží druhý podnět', function () {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);

    callDecision(app(StaySilentTool::class), ['reason' => 'nothing_new'], $turn);
    $second = callDecision(app(RevisitAtTool::class), ['when' => '2026-11-10T09:00:00+01:00', 'reason' => 'other'], $turn, key: "turn:{$turn->id}:2:0");

    expect($second->text)->toBe(DecisionToolOutcome::ALREADY_DECIDED)
        ->and($second->endsTurn)->toBeTrue()
        ->and(decisionsOf($a))->toHaveCount(1)
        ->and(decisionsOf($a)[0]->kind)->toBe(DecisionKind::Silent)
        ->and(revisitCuesOf($a))->toBe([]);
});

it('revisit_at s časem, který nejde přečíst nebo už byl: chyba pro model a nic se nezapíše', function (mixed $when) {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);

    $outcome = callDecision(app(RevisitAtTool::class), ['when' => $when, 'reason' => 'other'], $turn);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(RevisitAtTool::BAD_TIME)
        ->and(decisionsOf($a))->toBe([])
        ->and(revisitCuesOf($a))->toBe([]);
})->with([
    'minulost' => '2026-11-09T09:00:00+01:00',
    'bez posunu pásma' => '2026-11-10T09:00:00',
    'slovy' => 'zítra v devět',
    'ne řetězec' => 123,
]);

it('důvod mimo pevný výčet se zapíše jako other, no_decision model zvolit nemůže', function () {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);

    callDecision(app(StaySilentTool::class), ['reason' => 'no_decision'], $turn);

    expect(decisionsOf($a)[0]->reason)->toBe(DecisionReason::Other)
        ->and(DecisionReason::choosable())->not->toContain('no_decision')
        ->and(json_decode(app(StaySilentTool::class)->definition()->parametersSchema, true)['properties']['reason']['enum'])->toBe(DecisionReason::choosable());
});

it('rozhodnutí: RLS, izolace firem, událost bez osobních údajů a CHECK na revisit', function () {
    [$a, $b] = Companies::two();
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    callDecision(app(StaySilentTool::class), ['reason' => 'nothing_new'], watcherTurn($a, $room));
    $decision = decisionsOf($a)[0];
    $row = fn (array $over) => [
        'id' => (string) Str::uuid7(), 'turn_id' => (string) Str::uuid7(), 'subject_type' => 'room', 'subject_id' => $room,
        'kind' => 'silent', 'reason' => 'other', 'local_date' => '2026-11-09', 'created_at' => now(), ...$over,
    ];

    expect(CompanyContext::run($b->id, fn () => DB::table('assistant_decisions')->count()))->toBe(0)
        // Zápis mimo akci, do cizí firmy, `revisit` bez času i čas u `silent` databáze odmítne.
        ->and(fn () => CompanyContext::run($a->id, fn () => DB::table('assistant_decisions')->insert($row(['company_id' => $a->id]))))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($b, new InsertRow('assistant_decisions', $row(['company_id' => $a->id]))))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($a, new InsertRow('assistant_decisions', $row(['company_id' => $a->id, 'kind' => 'revisit']))))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($a, new InsertRow('assistant_decisions', $row(['company_id' => $a->id, 'revisit_at' => now()]))))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($a, new InsertRow('assistant_decisions', $row(['company_id' => $a->id, 'reason' => 'nonsense']))))->toThrow(QueryException::class);

    $events = CompanyActions::events($a, 'assistant.decision_recorded');
    expect($events)->toHaveCount(1)
        ->and($events[0]['aggregate_id'])->toBe($decision->id)
        ->and($events[0]['payload'])->toEqual(['target_type' => 'room', 'target_id' => $room, 'kind' => 'silent', 'reason' => 'nothing_new'])
        ->and(ForbiddenFields::in(new DecisionRecorded))->toBe([])
        ->and(CompanyActions::events($b, 'assistant.decision_recorded'))->toBe([]);
});

it('akce RecordDecision: revisit bez času a čas u silent jsou odmítnuté', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    $turn = (string) Str::uuid7();

    $noTime = CompanyActions::run($a, new RecordDecision($turn, 'room', $room, DecisionKind::Revisit, DecisionReason::Other, '2026-11-09'));
    $withTime = CompanyActions::run($a, new RecordDecision($turn, 'room', $room, DecisionKind::Silent, DecisionReason::Other, '2026-11-09', '2026-11-10T08:00:00Z'));

    expect($noTime->ok())->toBeFalse()
        ->and($withTime->ok())->toBeFalse()
        ->and(decisionsOf($a))->toBe([]);
});
