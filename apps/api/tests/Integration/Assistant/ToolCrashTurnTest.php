<?php

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OffSchemaReply;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\ToolCrashes\ToolCrash;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnAbandoned;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Memories;

/*
 * Výjimka nástroje se vrátí modelu jako chyba, neshodí tah (#1713, tabulka chování v ticketu): neočekávanou chybu
 * jádro nahlásí a Bára ji dostane jako výsledek s obecnou větou; výjimka infrastruktury dál propadne jobu.
 * Nástroj je jen v testu, jádro tahu se k němu chová jako ke kterémukoli jinému. Jeden test na řádek tabulky.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Exceptions::fake();
});

afterEach(fn () => Turns::repairInserts());

const CRASH_TOOL = 'crash_tool';

const CRASH_PHONE = '+420602111333';

/**
 * Zaregistruje v režimu `$mode` nástroj, který při každém spuštění zavolá `$run` (ten vyhodí výjimku).
 *
 * @param  Closure(ToolRun): ToolOutcome  $run
 */
function crashTool(AssistantMode $mode, Closure $run): void
{
    app()->instance('test.crash_tool', new class($mode, $run) implements Free, TurnTool
    {
        /** @param  Closure(ToolRun): ToolOutcome  $run */
        public function __construct(private AssistantMode $mode, private Closure $run) {}

        public function name(): string
        {
            return CRASH_TOOL;
        }

        public function definition(): Tool
        {
            return new Tool(CRASH_TOOL, 'Přečte stav.', '{"type":"object","properties":{}}');
        }

        public function riskType(): string
        {
            return self::class;
        }

        public function defer(ToolCall $call, ToolRun $run): ?Deferral
        {
            return null;
        }

        public function person(ToolCall $call, AssistantTurn $turn): ?string
        {
            return null;
        }

        public function modes(): array
        {
            return [$this->mode];
        }

        public function run(ToolCall $call, ToolRun $run): ToolOutcome
        {
            return ($this->run)($run);
        }
    });
    app()->tag(['test.crash_tool'], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);
}

/** Volání testovacího nástroje s id `$id`. */
function crashCall(string $id = 'call_crash'): Reply
{
    return Reply::withToolCall(CRASH_TOOL, [], id: $id);
}

/**
 * Stav tahů firmy v pořadí.
 *
 * @return list<mixed>
 */
function crashTurnStates(Company $company): array
{
    return array_column(Turns::all($company), 'state');
}

it('1: nástroj spadne na neočekávané chybě: Bára dostane obecnou chybu bez textu výjimky, tah doběhne a do paměti nástrojů nic nejde', function (AssistantMode $mode) {
    $crash = new RuntimeException('Interní detail: tabulka xyz, id 42.');
    crashTool($mode, fn () => throw $crash);

    $model = $mode === AssistantMode::Tradesman
        ? ToolMemories::say($this->scene, 'Jak to vypadá?', crashCall())
        : ToolMemories::customerSays($this->scene->company, CRASH_PHONE, 'Jak to vypadá?', crashCall());

    expect(RecordTools::results($model)[0])->toBe(['text' => ToolCrash::TEXT, 'error' => true])
        ->and(crashTurnStates($this->scene->company))->toBe(['done'])
        ->and(ToolMemories::records($this->scene->company))->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $e) => $e === $crash);
})->with([
    'tah řemeslníka' => [AssistantMode::Tradesman],
    'tah zákazníka' => [AssistantMode::Customer],
]);

it('2: nástroj spadne uprostřed zápisu: rozdělaná transakce se vrátí celá, nic nezůstane zapsané napůl', function () {
    $company = $this->scene->company;
    $written = null;
    crashTool(AssistantMode::Tradesman, function () use ($company, &$written): never {
        CompanyContext::run($company->id, function () use ($company, &$written): never {
            $written = Memories::id(Memories::remember($company, 'Zapsáno jen napůl.'));

            throw new RuntimeException('Druhá půlka zápisu spadla.');
        });
    });

    $model = ToolMemories::say($this->scene, 'Zapiš si to.', crashCall());

    expect($written)->not->toBeNull()
        ->and(Memories::count($company))->toBe(0)
        ->and(RecordTools::results($model)[0]['error'])->toBeTrue()
        ->and(crashTurnStates($company))->toBe(['done']);
});

it('3: spadne databáze, fronta, zámek nebo port modelu: výjimka propadne jobu, který tah zopakuje', function (Closure $failure) {
    $thrown = $failure();
    crashTool(AssistantMode::Tradesman, fn () => throw $thrown);

    expect(fn () => ToolMemories::say($this->scene, 'Jak to vypadá?', crashCall()))
        ->toThrow(fn (TurnFailed $e) => expect($e->getPrevious())->toBe($thrown));
    expect(crashTurnStates($this->scene->company))->toBe(['running']);
    Exceptions::assertNotReported(fn (Throwable $e) => $e === $thrown);
})->with([
    'databáze (i fronta a zámky v ní)' => [fn () => new QueryException('pgsql', 'select 1', [], new PDOException('SQLSTATE[08006]'))],
    'ztracené spojení' => [fn () => new LostConnectionException('Spojení spadlo.')],
    'čekání na zámek' => [fn () => new LockTimeoutException],
    'port modelu' => [fn () => ModelFailed::because('Výpadek poskytovatele.')],
    'kontrola tvrzení mimo schéma' => [fn () => new OffSchemaReply('Kontrola neodpověděla podle schématu.')],
    'klíč příkazu se právě provádí' => [fn () => new IdempotencyKeyConflict('Příkaz se právě provádí.')],
    'tah převzal jiný požadavek' => [fn () => new TurnAbandoned('turn')],
    'obalená chyba databáze' => [fn () => new RuntimeException('Obal.', previous: new PDOException('SQLSTATE[40P01]'))],
]);

it('4: chyba se opakuje: každý pád se nahlásí, třetí stejné volání brána odmítne a řemeslník dostane větu, ne ticho', function () {
    crashTool(AssistantMode::Tradesman, fn () => throw new LogicException('Pořád totéž.'));

    $model = ToolMemories::say($this->scene, 'Jak to vypadá?', crashCall('call_1'), crashCall('call_2'), crashCall('call_3'));
    $results = RecordTools::results($model);

    expect(array_column($results, 'text'))->toHaveCount(3)
        ->and(array_slice(array_column($results, 'text'), 0, 2))->toBe([ToolCrash::TEXT, ToolCrash::TEXT])
        ->and($results[2]['text'])->not->toBe(ToolCrash::TEXT)
        ->and(array_column($results, 'error'))->toBe([true, true, true])
        ->and(crashTurnStates($this->scene->company))->toBe(['done'])
        ->and(array_column(TradesmanTurns::entries($this->scene), 0))->toBe(['text_user', 'text_assistant'])
        ->and(json_encode(TradesmanTurns::entries($this->scene), JSON_UNESCAPED_UNICODE))->toContain('Hotovo.');
    Exceptions::assertReportedCount(2);
});

it('2: nástroj po uloženém zápisu padá pokaždé: tah padá jobu až do vyčerpání pokusů a skončí zálohou, zápis je v databázi jednou', function () {
    $company = $this->scene->company;
    $actor = Memories::tradesman($company);
    crashTool(AssistantMode::Tradesman, function (ToolRun $run) use ($company, $actor): never {
        Memories::remember($company, 'Zapsáno před pádem.', actor: $actor, key: $run->idempotencyKey);

        throw new RuntimeException('Oznámení po zápisu spadlo.');
    });
    FakeModel::swap([crashCall(), Reply::withText('Tohle se nezavolá.')]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Zapiš si to.']);

    foreach (range(1, AssistantTurns::MAX_ATTEMPTS) as $attempt) {
        expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class, 'Oznámení po zápisu spadlo.');
    }
    TradesmanTurns::run($this->scene);
    [$turn] = Turns::all($company);

    expect($turn)->state->toBe('failed')->error->toBe('resume_limit')
        ->and(Memories::count($company))->toBe(1);
    Exceptions::assertNotReported(fn (Throwable $e) => $e->getMessage() === 'Oznámení po zápisu spadlo.');
});

it('4: nástroj na odpověď padá pokaždé: pád je formální neúspěch a tah skončí po stropu pokusů, ne po desítkách kol', function () {
    $company = $this->scene->company;
    $room = ReplyTurns::room($company);
    $crash = fn () => throw new RuntimeException('Kontrola spadla.');
    $model = FakeModel::swap([
        ReplyTurns::call('Přijedeme zítra.', id: 'call_1'), $crash,
        ReplyTurns::call('Přijedeme zítra.', id: 'call_2'), $crash,
        ReplyTurns::call('Přijedeme zítra.', id: 'call_3'), $crash,
        ReplyTurns::call('Přijedeme zítra.', id: 'call_4'),
    ]);

    Turns::run($company, $room);

    expect($model->remaining())->toBe(0)
        ->and(ReplyTurns::results($model))->toBe(array_fill(0, 3, [ToolCrash::TEXT, true]))
        ->and(crashTurnStates($company))->toBe(['done']);
    Exceptions::assertReportedCount(3);
});
