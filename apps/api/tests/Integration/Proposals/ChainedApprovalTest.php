<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;

/*
 * Schválení po krocích (#352, rozhodnutí orchestrátora 22. 11. 2026, D7): řetěz dvou odložených příkazů,
 * které exekutor provede po jednom, každý ve vlastní transakci konzumenta. Mezi kroky je `proposal.step_executed`,
 * návrh se vyřídí až po posledním kroku nebo po prvním, který neprošel.
 */

// Exekutor je konzument logu: vidí jen commitnuté události, proto bez obalující transakce.
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Queue::fake();
});

/**
 * Řetěz testovacích příkazů; `true` u kroku ho nechá odmítnout.
 *
 * @return array{type: string, input: array{steps: list<array{type: string, input: array<string, bool>}>}}
 */
function chainOf(bool ...$fails): array
{
    return ['type' => ChainCommand::NAME, 'input' => ['steps' => array_map(
        fn (bool $fail) => ['type' => 'test_command', 'input' => $fail ? ['fail' => true] : []],
        array_values($fails),
    )]];
}

/** Schválený řetěz v nové místnosti; vrátí firmu, místnost a ID návrhu. */
function approvedChain(bool ...$fails): array
{
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room, chainOf(...$fails));
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    return [$a, $room, $approval];
}

function runChainExecutor(): void
{
    app(EventConsumers::class)->run();
}

/** @return list<string> klíče příkazů, které testovací příkaz dostal, v pořadí provedení */
function chainKeys(): array
{
    return array_map(fn (array $executed) => $executed['command']->idempotencyKey, TestCommand::$executed);
}

/** @return list<mixed> payloady událostí návrhu daného typu */
function chainEvents(Company $company, string $type): array
{
    return array_column(array_values(array_filter(People::events($company, 'proposal.'), fn (array $event) => $event['type'] === $type)), 'payload');
}

/** @return list<array{kind: string, deferred_command: string|null, result: mixed}> */
function chainSteps(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->orderBy('created_at')->get()
        ->map(fn (AssistantStep $step) => ['kind' => $step->kind->value, 'deferred_command' => $step->deferred_command, 'result' => $step->result])->all());
}

it('schválený řetěz provede kroky po jednom, každý se svým klíčem, a návrh vyřídí až po posledním', function () {
    [$a, $room, $approval] = approvedChain(false, false);

    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command"])
        ->and(chainEvents($a, 'proposal.step_executed'))->toBe([['step' => 0]])
        ->and(chainEvents($a, 'proposal.settled'))->toBe([])
        ->and(Proposals::load($a, $approval)->settled_at)->toBeNull();

    runChainExecutor();
    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command", "proposal:{$approval}:command:1"])
        ->and(chainEvents($a, 'proposal.step_executed'))->toBe([['step' => 0]])
        ->and(chainEvents($a, 'proposal.settled'))->toHaveCount(1)
        ->and(chainEvents($a, 'proposal.settled')[0])->toMatchArray(['outcome' => 'approved', 'subject_id' => $room])
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'did'])
        ->and(chainSteps($a)[1])->toMatchArray(['deferred_command' => ChainCommand::NAME, 'result' => ['outcome' => 'ok', 'reason' => null]]);
});

it('opakované zpracování proposal.step_executed další krok neprovede dvakrát ani návrh nevyřídí dvakrát', function () {
    [$a, , $approval] = approvedChain(false, false);
    runChainExecutor();
    runChainExecutor();
    $event = CompanyContext::run($a->id, function () {
        $id = DB::table('domain_events')->where('type', 'proposal.step_executed')->value('id');

        return is_string($id) ? app(EventLog::class)->findById($id) : null;
    });

    CompanyContext::run($a->id, fn () => app(ProposalExecutor::class)->handle($event ?? throw new LogicException('Krok v logu není.')));
    $invocations = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command:1")->count());

    expect($invocations)->toBe(1)
        ->and(chainEvents($a, 'proposal.step_executed'))->toHaveCount(1)
        ->and(chainEvents($a, 'proposal.settled'))->toHaveCount(1)
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'did']);
});

it('když druhý krok neprojde, první platí, návrh je failed s důvodem a parťák se nad ním zamyslí', function () {
    [$a, $room, $approval] = approvedChain(false, true);

    // Třetí běh dá podnětům i vyřízení z druhého běhu, ať je konzument v pořadí kdekoli.
    runChainExecutor();
    runChainExecutor();
    runChainExecutor();
    $firstOk = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command")->value('outcome'));
    $cued = CompanyContext::run($a->id, fn () => AssistantCue::query()->where('subject_type', 'room')->where('subject_id', $room)->exists());

    expect(chainKeys())->toHaveCount(2)
        ->and($firstOk)->toBe(Outcome::Ok->value)
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(chainSteps($a)[1]['result'])->toEqual(['outcome' => Outcome::Rejected->value, 'reason' => 'Testovací příkaz odmítnut.'])
        ->and(array_column(chainEvents($a, 'proposal.settled'), 'outcome'))->toBe(['failed'])
        ->and($cued)->toBeTrue();
});

it('když první krok neprojde, druhý se neprovede a návrh je failed', function () {
    [$a, , $approval] = approvedChain(true, false);

    runChainExecutor();
    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command"])
        ->and(chainEvents($a, 'proposal.step_executed'))->toBe([])
        ->and(array_column(chainEvents($a, 'proposal.settled'), 'outcome'))->toBe(['failed']);
});

it('návrh s jedním příkazem běží jako dřív: jeden klíč a bez proposal.step_executed', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runChainExecutor();
    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command"])
        ->and(chainEvents($a, 'proposal.step_executed'))->toBe([])
        ->and(array_column(chainEvents($a, 'proposal.settled'), 'outcome'))->toBe(['approved']);
});

it('řetěz, který nejde provést po krocích, návrh nezaloží', function (array $steps) {
    [$a] = Companies::two();
    $room = Proposals::room($a);

    $result = Proposals::raise($a, 'approval', ['text' => 'Provést?', 'command' => ['type' => ChainCommand::NAME, 'input' => ['steps' => $steps]]], $room);

    expect($result->outcome)->toBe(Outcome::Rejected);
})->with([
    'jeden krok' => [[['type' => 'test_command', 'input' => []]]],
    'tři kroky' => [array_fill(0, 3, ['type' => 'test_command', 'input' => []])],
    'řetěz v řetězu' => [[['type' => 'test_command', 'input' => []], chainOf(false, false)]],
    'neznámý příkaz' => [[['type' => 'test_command', 'input' => []], ['type' => 'neexistuje', 'input' => []]]],
    'krok s podpisem' => [[['type' => 'test_command', 'input' => []], ['type' => 'test_money', 'input' => []]]],
    'neplatný vstup kroku' => [[['type' => 'test_command', 'input' => []], ['type' => 'test_command', 'input' => ['navic' => true]]]],
    'krok bez vstupu' => [[['type' => 'test_command', 'input' => []], ['type' => 'test_command']]],
]);

it('řetěz se sám neprovede: kroky provádí jen exekutor', function () {
    [$a] = Companies::two();
    $command = new ApprovedCommand($a->id, 'user', 'proposal', 'hash', new SubjectRef('room', 'room'), chainOf(false, false)['input'], [], 'key', null);

    $result = app(ChainCommand::class)->execute(Actor::system($a->id), $command);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toBe(['code' => 'stepwise_command']);
});
