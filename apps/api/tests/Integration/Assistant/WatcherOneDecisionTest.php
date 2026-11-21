<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tabulka testů #224 (schválil zakladatel), řádky „bez rozhodnutí“, „volání nad pojistkou“ a „`stay_silent` bez kroku
 * v deníku“ (#1094), šev 3 s fake modelem: myslící tah z podnětu skončí právě jedním rozhodnutím. Bez rozhodnutí
 * i na stropu volání dostane jedno vynucené volání se schématem `stay_silent`; když ani to nevyjde, kód zapíše
 * `stay_silent(no_decision)`. Zákazník nic, řemeslník žádné předání. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

/** Kolikáté volání nástrojů je první nad pojistkou Hlídače (#1272). */
const WATCHER_OVER_LIMIT = 21;

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    // Testy, které nechají subjekt zmizet při čtení podnětů, po sobě posluchače uklidí.
    Event::forget('eloquent.retrieved: '.AssistantCue::class);
});

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/** @return array{Company, string} firma a místnost s jedním čekajícím podnětem */
function decidingRoom(): array
{
    $company = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));

    return [$company, $room];
}

/** @return list<array{string, string, string|null}> druh, důvod a návrh rozhodnutí firmy */
function oneDecisionOf(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_decisions')->orderBy('created_at')->get()
        ->map(fn (object $d) => [$d->kind, $d->reason, $d->proposal_id])->all());
}

/** Kroky deníku (`assistant_steps`) firmy. */
function stepLogOf(Company $company): int
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_steps')->count());
}

it('bez rozhodnutí: jedno vynucené volání se schématem stay_silent zapíše jeho mlčení; zákazník nic, bez předání', function () {
    [$a, $room] = decidingRoom();
    $model = FakeModel::swap([Reply::withText('Nic nového, nechám to být.'), ReplyTurns::forcedSilence('nothing_new')]);

    Turns::run($a, $room, AssistantMode::Watcher);
    [$turn] = Turns::all($a);
    [, $forced] = $model->prompts();

    expect($model->prompts())->toHaveCount(2)
        ->and($forced->outputSchema?->name)->toBe(StaySilentTool::NAME)
        ->and($turn->state)->toBe('done')
        ->and(oneDecisionOf($a))->toBe([['silent', 'nothing_new', null]])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($a, $room))->toBe([]);
});

it('bez rozhodnutí, ani vynucené volání nevyjde: kód zapíše stay_silent(no_decision), model se víc nevolá; zákazník nic, bez předání', function () {
    [$a, $room] = decidingRoom();
    $model = FakeModel::swap([Reply::withText('Hmm.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room, AssistantMode::Watcher);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(0)
        ->and([$turn->state, $turn->error])->toBe(['done', null])
        ->and(oneDecisionOf($a))->toBe([['silent', 'no_decision', null]])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($a, $room))->toBe([]);
});

it('volání nad pojistkou: první nad ní odmítnuto, tah skončí vynuceným voláním se schématem stay_silent', function () {
    [$a, $room] = decidingRoom();
    $read = fn (int $n) => Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'people', 'limit' => $n], id: "call_read_{$n}");
    $model = FakeModel::swap([...array_map($read, range(1, WATCHER_OVER_LIMIT)), ReplyTurns::forcedSilence('waiting_for_customer')]);

    Turns::run($a, $room, AssistantMode::Watcher);
    $gate = array_values(array_filter(Turns::steps($a), fn (string $step) => str_starts_with($step, 'gate_decision')));
    $overLimit = CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'gate_decision')->where('tool_call_id', 'call_read_'.WATCHER_OVER_LIMIT)->value('gate_reason'));
    $prompts = $model->prompts();
    $forced = $prompts[array_key_last($prompts)];
    $beforeOver = $prompts[array_key_last($prompts) - 1];

    expect($model->prompts())->toHaveCount(WATCHER_OVER_LIMIT + 1)
        ->and($gate)->toBe([...array_fill(0, WATCHER_OVER_LIMIT - 1, 'gate_decision:execute'), 'gate_decision:reject', 'gate_decision:execute'])
        ->and($overLimit)->toBe(ToolCalls::OVER_LIMIT)
        ->and($forced->outputSchema?->name)->toBe(StaySilentTool::NAME)
        // Vynucené volání jde nad odpovědí s prvním nadlimitním voláním a výsledkem jejího (odmítnutého) volání.
        ->and(count($forced->messages))->toBe(count($beforeOver->messages) + 2)
        ->and(oneDecisionOf($a))->toBe([['silent', 'waiting_for_customer', null]])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('volání nad pojistkou a vynucené volání nevyjde: stay_silent(no_decision), bez předání', function () {
    [$a, $room] = decidingRoom();
    $read = fn (int $n) => Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'people', 'limit' => $n], id: "call_read_{$n}");
    $model = FakeModel::swap([...array_map($read, range(1, WATCHER_OVER_LIMIT)), ReplyTurns::forcedFails()]);

    Turns::run($a, $room, AssistantMode::Watcher);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(0)
        ->and([$turn->state, $turn->error])->toBe(['done', null])
        ->and(oneDecisionOf($a))->toBe([['silent', 'no_decision', null]])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('strop volání po pádu uprostřed vynuceného rozhodnutí: obnovený tah model nevolá a zapíše jedno rozhodnutí', function () {
    [$a, $room] = decidingRoom();
    $read = fn (int $n) => Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'people', 'limit' => $n], id: "call_read_{$n}");
    FakeModel::swap([...array_map($read, range(1, WATCHER_OVER_LIMIT)), ReplyTurns::forcedSilence('nothing_new')]);
    Turns::breakInserts('assistant_decisions');

    expect(fn () => Turns::run($a, $room, AssistantMode::Watcher))->toThrow(TurnFailed::class);

    Turns::repairInserts();
    $model = FakeModel::swap([]);
    Turns::run($a, $room, AssistantMode::Watcher);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toBe([])
        ->and($turn->state)->toBe('done')
        ->and(oneDecisionOf($a))->toBe([['silent', 'nothing_new', null]])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('tah, který jednal a došel na strop volání: zapíše acted s návrhem bez vynuceného volání', function () {
    [$a, $room] = decidingRoom();
    $read = fn (int $n) => Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'people', 'limit' => $n], id: "call_read_{$n}");
    $model = FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník čeká na termín opravy baterie, mám mu nabídnout čtvrtek?'], id: 'call_ask'),
        ...array_map($read, range(2, WATCHER_OVER_LIMIT)),
    ]);

    Turns::run($a, $room, AssistantMode::Watcher);
    $proposal = CompanyContext::run($a->id, fn () => DB::table('proposals')->where('type', 'question')->value('id'));

    expect($model->prompts())->toHaveCount(WATCHER_OVER_LIMIT)
        ->and(array_map(fn ($prompt) => $prompt->outputSchema, $model->prompts()))->toBe(array_fill(0, WATCHER_OVER_LIMIT, null))
        ->and($proposal)->not->toBeNull()
        ->and(oneDecisionOf($a))->toBe([['acted', 'other', $proposal]])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

/** Zakázka Petra Svobody s podnětem; vrátí firmu a zakázku. */
function vanishingJob(): array
{
    $a = Companies::create('Hájek podlahy');
    $job = Jobs::create($a, People::create($a, 'Petr Svoboda', '+420602333444'), 'Koupelna Svoboda');
    CompanyActions::run($a, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));

    return [$a, $job];
}

/** Změna řádků pod vlastníkem schématu bez kontroly cizích klíčů. */
function withoutForeignKeys(Closure $change): void
{
    DB::connection(Connections::OWNER)->transaction(function ($owner) use ($change) {
        $owner->statement('set local session_replication_role = replica');
        $change($owner);
    });
}

/**
 * Zakázka zmizí, až tah čte své podněty (`turn_id` už je), tedy po kontrole, že subjekt je. Vrátí příznak,
 * že se to stalo, ať test nepřejde tiše, když se pořadí čtení změní.
 */
function jobVanishesWhenTurnReadsCues(string $job): stdClass
{
    $vanished = (object) ['fired' => false];
    AssistantCue::retrieved(function (AssistantCue $cue) use ($vanished, $job) {
        if (! $vanished->fired && $cue->turn_id !== null) {
            $vanished->fired = true;
            withoutForeignKeys(fn ($owner) => $owner->table('jobs')->where('id', $job)->delete());
        }
    });

    return $vanished;
}

/** Odpověď modelu `stay_silent`, před kterou zakázka zmizí: zápis rozhodnutí pak odmítne `subject_not_found`. */
function silentAfterJobVanishes(string $job): Closure
{
    return function () use ($job) {
        // Zakázka v aplikaci smazat nejde (domain_events jsou jen k zápisu); test ji odstraní bez kontroly cizích klíčů.
        withoutForeignKeys(fn ($owner) => $owner->table('jobs')->where('id', $job)->delete());

        return ReplyTurns::silent();
    };
}

it('stay_silent, které nejde zapsat (subjekt zmizel během tahu): pokusy mají strop, pak záloha bez rozhodnutí (subjekt není); zákazník nic, bez předání', function () {
    [$a, $job] = vanishingJob();
    $model = FakeModel::swap([silentAfterJobVanishes($job), ReplyTurns::silent(), ReplyTurns::silent(), ReplyTurns::silent()]);

    app(AssistantTurns::class)->run($a->id, 'job', $job, AssistantMode::Watcher);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(2)
        ->and($model->remaining())->toBe(2)
        ->and([$turn->state, $turn->error])->toBe(['done', null])
        ->and(oneDecisionOf($a))->toBe([])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('obnova po pádu za neúspěšným stay_silent: přehrané podání pokus znovu nezapočte, Bára dostane ještě jeden', function () {
    [$a, $job] = vanishingJob();
    $row = (array) DB::connection(Connections::OWNER)->table('jobs')->where('id', $job)->first();
    FakeModel::swap([
        silentAfterJobVanishes($job),
        function () {
            // Tah spadne při uložení další odpovědi, po zapsaném neúspěchu prvního podání.
            Turns::breakInserts('assistant_turn_steps', 'model_reply');

            return ReplyTurns::silent();
        },
    ]);

    expect(fn () => app(AssistantTurns::class)->run($a->id, 'job', $job, AssistantMode::Watcher))->toThrow(TurnFailed::class);

    Turns::repairInserts();
    // Obnovený tah nad zmizelou zakázkou skončí bez modelu (#1146), proto se zakázka vrátí a zmizí znovu až po
    // kontrole vstupů, když tah čte své podněty: přehrané podání pak neprojde stejně jako poprvé.
    withoutForeignKeys(fn ($owner) => $owner->table('jobs')->insert($row));
    $vanished = jobVanishesWhenTurnReadsCues($job);
    $model = FakeModel::swap([ReplyTurns::silent(), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($a->id, 'job', $job, AssistantMode::Watcher);
    [$turn] = Turns::all($a);

    expect($vanished->fired)->toBeTrue()
        ->and($model->prompts())->toHaveCount(1)
        ->and([$turn->state, $turn->error])->toBe(['done', null])
        ->and(oneDecisionOf($a))->toBe([])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('subjekt zmizí mezi kontrolou vstupů a složkou: pokus tahu spadne, další skončí bez vstupů a bez modelu', function () {
    [$a, $job] = vanishingJob();
    $vanished = jobVanishesWhenTurnReadsCues($job);
    $model = FakeModel::swap([]);

    expect(fn () => app(AssistantTurns::class)->run($a->id, 'job', $job, AssistantMode::Watcher))->toThrow(TurnFailed::class);

    app(AssistantTurns::class)->run($a->id, 'job', $job, AssistantMode::Watcher);
    [$turn] = Turns::all($a);

    expect($vanished->fired)->toBeTrue()
        ->and($model->prompts())->toBe([])
        ->and([$turn->state, $turn->error])->toBe(['failed', 'inputs_gone'])
        ->and(oneDecisionOf($a))->toBe([])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('stay_silent(waiting_for_customer) ve skutečném tahu: rozhodnutí silent, žádný krok v deníku, žádná zpráva, bez vynucení', function () {
    [$a, $room] = decidingRoom();
    $model = FakeModel::swap([Reply::withToolCall(StaySilentTool::NAME, ['reason' => 'waiting_for_customer'], id: 'call_silent')]);

    Turns::run($a, $room, AssistantMode::Watcher);

    expect($model->prompts())->toHaveCount(1)
        ->and(oneDecisionOf($a))->toBe([['silent', 'waiting_for_customer', null]])
        ->and(stepLogOf($a))->toBe(0)
        ->and(Turns::outbound($a, $room))->toBe([])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('tah, který jednal (otázka řemeslníkovi) a nerozhodl: rozhodnutí acted s návrhem a důvodem other, bez vynucení', function () {
    [$a, $room] = decidingRoom();
    $model = FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník čeká na termín opravy baterie, mám mu nabídnout čtvrtek?'], id: 'call_ask'),
        Reply::withText('Zeptala jsem se.'),
    ]);

    Turns::run($a, $room, AssistantMode::Watcher);
    $proposal = CompanyContext::run($a->id, fn () => DB::table('proposals')->where('type', 'question')->value('id'));

    expect($model->prompts())->toHaveCount(2)
        ->and($proposal)->not->toBeNull()
        ->and(oneDecisionOf($a))->toBe([['acted', 'other', $proposal]])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});
