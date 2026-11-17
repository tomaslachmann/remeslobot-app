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
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Tabulka testů #224 (schválil zakladatel 5. 11. 2026), řádky o nástrojích `revisit_at` a `stay_silent`
 * (#1092): rozhodnutí myslícího tahu je jedno, zapisuje ho akce a podnět `revisit` vzniká jen pro subjekt
 * téže firmy a patří jen k tahu firmy nad týmž subjektem. Model je fake, nástroje se volají přímo; konec
 * skutečného tahu a záloha schématem jsou ve `WatcherOneDecisionTest` (#1094). „Teď“ je pondělí 9. 11. 2026
 * 10:00 (pásmo firmy +01:00).
 */

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

/** Zapsaný tah Hlídače nad subjektem `$subjectId` druhu `$type` firmy `$company`. */
function watcherTurn(Company $company, string $subjectId, string $type = RoomTurnSubject::NAME): AssistantTurn
{
    $id = Turns::finished($company, AssistantMode::Watcher, $subjectId, $type);

    return new AssistantTurn($id, $company->id, AssistantMode::Watcher, $type, $subjectId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
}

/** Volání nástroje `$tool` s `$input` v tahu `$turn` za firmu `$as`. */
function callDecision(object $tool, array $input, AssistantTurn $turn, ?string $key = null): ToolOutcome
{
    $call = new ToolCall('call_decision', $tool->name(), json_encode($input, JSON_THROW_ON_ERROR));

    return $tool->run($call, new ToolRun($turn, $key ?? "turn:{$turn->id}:1:0", Actor::assistant($turn->companyId)));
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
        // Na skutečném tahu to ověřuje `WatcherOneDecisionTest`; tady nástroj volaný přímo.
        ->and(CompanyContext::run($a->id, fn () => DB::table('assistant_steps')->count()))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('direction', 'outbound')->count()))->toBe(0);
});

/** Subjekt druhu `$type` firmy `$company`: místnost, zakázka, nebo firma sama. */
function subjectOf(string $type, Company $company): string
{
    return match ($type) {
        'room' => (string) Rooms::sms($company, '+420777123456')->roomId,
        'job' => Jobs::create($company, People::create($company, 'Petr Svoboda', '+420602333444'), 'Koupelna Svoboda'),
        'company' => $company->id,
    };
}

it('revisit_at i stay_silent nad subjektem jiné firmy: odmítnuto, rozhodnutí ani podnět nevzniknou v žádné z firem', function (string $type) {
    [$a, $b] = Companies::two();
    $subjectOfA = subjectOf($type, $a);
    $turn = fn () => watcherTurn($b, $subjectOfA, $type);

    $revisit = callDecision(app(RevisitAtTool::class), ['when' => '2026-11-10T09:00:00+01:00', 'reason' => 'other'], $turn());
    $silent = callDecision(app(StaySilentTool::class), ['reason' => 'other'], $turn());

    expect($revisit->isError)->toBeTrue()
        ->and($silent->isError)->toBeTrue()
        ->and(decisionsOf($a))->toBe([])
        ->and(decisionsOf($b))->toBe([])
        ->and(revisitCuesOf($a))->toBe([])
        ->and(revisitCuesOf($b))->toBe([]);
})->with(['room', 'job', 'company']);

it('nástroje rozhodnutí nad subjektem vlastní firmy projdou, nad neexistujícím ID subjektu jsou odmítnuté', function (string $type) {
    $a = Companies::create('Hájek podlahy');
    $own = subjectOf($type, $a);
    $turn = fn (string $subjectId) => watcherTurn($a, $subjectId, $type);

    $missing = callDecision(app(StaySilentTool::class), ['reason' => 'other'], $turn((string) Str::uuid7()));
    $found = callDecision(app(StaySilentTool::class), ['reason' => 'other'], $turn($own));

    expect($missing->isError)->toBeTrue()
        ->and($found->isError)->toBeFalse()
        ->and(decisionsOf($a))->toHaveCount(1)
        ->and(decisionsOf($a)[0]->subject_id)->toBe($own);
})->with(['room', 'job', 'company']);

it('tah má nejvýš jedno rozhodnutí: druhé volání nic nezapíše a nezaloží druhý podnět', function () {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);

    callDecision(app(StaySilentTool::class), ['reason' => 'nothing_new'], $turn);
    $second = callDecision(app(RevisitAtTool::class), ['when' => '2026-11-10T09:00:00+01:00', 'reason' => 'other'], $turn, key: "turn:{$turn->id}:2:0");

    expect($second->text)->toBe(StaySilentTool::ALREADY_DECIDED)
        ->and($second->endsTurn)->toBeTrue()
        ->and(decisionsOf($a))->toHaveCount(1)
        ->and(decisionsOf($a)[0]->kind)->toBe(DecisionKind::Silent)
        ->and(revisitCuesOf($a))->toBe([]);
});

it('revisit_at s časem, který nejde přečíst: chyba pro model a nic se nezapíše', function (mixed $when) {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);

    $outcome = callDecision(app(RevisitAtTool::class), ['when' => $when, 'reason' => 'other'], $turn);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(RevisitAtTool::BAD_TIME)
        ->and(decisionsOf($a))->toBe([])
        ->and(revisitCuesOf($a))->toBe([]);
})->with([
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
    $turn = watcherTurn($a, $room)->id;

    $noTime = CompanyActions::run($a, new RecordDecision($turn, 'room', $room, DecisionKind::Revisit, DecisionReason::Other, '2026-11-09'));
    $withTime = CompanyActions::run($a, new RecordDecision($turn, 'room', $room, DecisionKind::Silent, DecisionReason::Other, '2026-11-09', '2026-11-10T08:00:00Z'));

    expect($noTime->ok())->toBeFalse()
        ->and($withTime->ok())->toBeFalse()
        ->and(decisionsOf($a))->toBe([]);
});

it('revisit_at: čas od 5 minut do 90 dní od teď projde, mimo meze je chyba s radou a nic se nezapíše', function (string $when, bool $accepted) {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);

    $outcome = callDecision(app(RevisitAtTool::class), ['when' => $when, 'reason' => 'other'], $turn);

    expect($outcome->isError)->toBe(! $accepted)
        ->and(decisionsOf($a))->toHaveCount($accepted ? 1 : 0)
        ->and(revisitCuesOf($a))->toHaveCount($accepted ? 1 : 0);
    if (! $accepted) {
        expect($outcome->text)->not->toBe(RevisitAtTool::BAD_TIME)->toContain('Čas „when“');
    }
})->with([
    'minulost' => ['2026-11-09T09:00:00+01:00', false],
    'za 4 minuty 59 sekund' => ['2026-11-09T10:04:59+01:00', false],
    'za přesně 5 minut' => ['2026-11-09T10:05:00+01:00', true],
    'za přesně 90 dní' => ['2027-02-07T10:00:00+01:00', true],
    'za 90 dní a sekundu' => ['2027-02-07T10:00:01+01:00', false],
    'rok 9999' => ['9999-01-01T09:00:00+01:00', false],
]);

it('stay_silent obnovený po půlnoci pod stejným klíčem vrátí uložený výsledek, ne konflikt klíče', function () {
    $a = Companies::create('Hájek podlahy');
    $turn = watcherTurn($a, (string) Rooms::sms($a, '+420777123456')->roomId);
    $this->travelTo(Appointments::at('2026-11-09 23:59'));

    callDecision(app(StaySilentTool::class), ['reason' => 'nothing_new'], $turn);
    $this->travelTo(Appointments::at('2026-11-10 00:01'));
    $again = callDecision(app(StaySilentTool::class), ['reason' => 'nothing_new'], $turn);

    expect($again->isError)->toBeFalse()
        ->and($again->text)->toBe(StaySilentTool::SILENT)
        ->and(decisionsOf($a))->toHaveCount(1)
        ->and((string) decisionsOf($a)[0]->local_date)->toStartWith('2026-11-09');
});

it('akce RecordDecision: tah, který není, je jiné firmy nebo jiného subjektu, rozhodnutí nedostane', function () {
    [$a, $b] = Companies::two();
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    $other = (string) Rooms::sms($a, '+420777999888')->roomId;
    $decide = fn (string $turnId) => CompanyActions::run($a, new RecordDecision($turnId, 'room', $room, DecisionKind::Silent, DecisionReason::Other, '2026-11-09'));

    $missing = $decide((string) Str::uuid7());
    $foreign = $decide(Turns::finished($b, AssistantMode::Watcher, $room));
    $otherSubject = $decide(watcherTurn($a, $other)->id);
    $own = $decide(watcherTurn($a, $room)->id);

    expect([$missing->ok(), $foreign->ok(), $otherSubject->ok(), $own->ok()])->toBe([false, false, false, true])
        ->and(array_map(fn ($result) => $result->rejectionCode('none'), [$missing, $foreign, $otherSubject]))->toBe(['turn_not_found', 'turn_not_found', 'turn_not_found'])
        ->and(decisionsOf($a))->toHaveCount(1)
        ->and(decisionsOf($b))->toBe([]);
});
