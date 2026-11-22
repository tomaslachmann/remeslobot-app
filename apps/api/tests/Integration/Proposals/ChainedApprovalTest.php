<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RecordCommandStep;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\ChainStepCommand;
use Tests\Support\Proposals\TestCommand;

/*
 * Schválení po krocích (#352, rozhodnutí orchestrátora 22. 11. 2026, D7): řetěz dvou odložených příkazů (kroků
 * příkazu), které exekutor provede po jednom, každý ve vlastní transakci konzumenta. Mezi kroky příkazu je
 * `proposal.command_step_executed` a provedený krok příkazu má vlastní krok deníku `did` (review #1319 S2); návrh
 * se vyřídí až po posledním kroku příkazu nebo po prvním, který neprošel. Co řetěz přijme, je v
 * `ChainStepsTest`.
 */

// Exekutor je konzument logu: vidí jen commitnuté události, proto bez obalující transakce.
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    ChainStepCommand::register();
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
        fn (bool $fail) => ['type' => ChainStepCommand::NAME, 'input' => $fail ? ['fail' => true] : []],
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

/** @return list<array{kind: string, deferred_command: string|null, result: mixed, action_invocation_id: string|null}> */
function chainSteps(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (AssistantStep $step) => ['kind' => $step->kind->value, 'deferred_command' => $step->deferred_command, 'result' => $step->result, 'action_invocation_id' => $step->action_invocation_id])->all());
}

/** ID záznamu příkazu s klíčem `$key`. */
function chainInvocation(Company $company, string $key): ?string
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('idempotency_key', $key)->value('id'));
}

/** Uložená událost návrhu daného typu, jak ji dostane konzument. */
function chainStoredEvent(Company $company, string $type): StoredEvent
{
    return CompanyContext::run($company->id, function () use ($type) {
        $id = DB::table('domain_events')->where('type', $type)->value('id');

        return is_string($id) ? app(EventLog::class)->findById($id) : null;
    }) ?? throw new LogicException("Událost {$type} v logu není.");
}

it('schválený řetěz provede kroky po jednom, každý se svým klíčem a krokem deníku, a návrh vyřídí až po posledním', function () {
    [$a, $room, $approval] = approvedChain(false, false);

    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command"])
        ->and(chainEvents($a, 'proposal.command_step_executed'))->toBe([['step' => 0]])
        ->and(chainEvents($a, 'proposal.settled'))->toBe([])
        ->and(Proposals::load($a, $approval)->settled_at)->toBeNull()
        ->and(chainSteps($a)[1] ?? null)->toEqual([
            'kind' => 'did', 'deferred_command' => ChainStepCommand::NAME, 'result' => ['outcome' => 'ok', 'reason' => null, 'step' => 0],
            'action_invocation_id' => chainInvocation($a, "proposal:{$approval}:command"),
        ]);

    runChainExecutor();
    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command", "proposal:{$approval}:command:1"])
        ->and(chainEvents($a, 'proposal.command_step_executed'))->toBe([['step' => 0]])
        ->and(chainEvents($a, 'proposal.settled'))->toHaveCount(1)
        ->and(chainEvents($a, 'proposal.settled')[0])->toMatchArray(['outcome' => 'approved', 'subject_id' => $room])
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'did', 'did'])
        ->and(chainSteps($a)[2])->toEqual([
            'kind' => 'did', 'deferred_command' => ChainCommand::NAME, 'result' => ['outcome' => 'ok', 'reason' => null, 'step' => 1],
            'action_invocation_id' => chainInvocation($a, "proposal:{$approval}:command:1"),
        ])
        // Deník zpráv páruje změnu stavu zprávy návrhu s posledním krokem „udělal“: u řetězu s krokem vyřízení.
        ->and(CompanyContext::run($a->id, fn () => app(Steps::class)->ofProposal($approval)))
        ->toBe(CompanyContext::run($a->id, fn () => AssistantStep::query()->where('proposal_id', $approval)->where('deferred_command', ChainCommand::NAME)->value('id')));
});

it('opakované zpracování proposal.command_step_executed další krok neprovede dvakrát ani návrh nevyřídí dvakrát', function () {
    [$a, , $approval] = approvedChain(false, false);
    runChainExecutor();
    runChainExecutor();
    $event = chainStoredEvent($a, 'proposal.command_step_executed');

    CompanyContext::run($a->id, fn () => app(ProposalExecutor::class)->handle($event));
    $invocations = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command:1")->count());

    expect($invocations)->toBe(1)
        ->and(chainEvents($a, 'proposal.command_step_executed'))->toHaveCount(1)
        ->and(chainEvents($a, 'proposal.settled'))->toHaveCount(1)
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'did', 'did']);
});

it('opakované proposal.answered po prvním kroku ho neprovede znovu ani nezapíše druhý krok příkazu či deníku', function () {
    [$a, , $approval] = approvedChain(false, false);
    runChainExecutor();
    $event = chainStoredEvent($a, 'proposal.answered');

    CompanyContext::run($a->id, fn () => app(ProposalExecutor::class)->handle($event));
    $invocations = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command")->count());

    expect($invocations)->toBe(1)
        ->and(chainEvents($a, 'proposal.command_step_executed'))->toBe([['step' => 0]])
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'did'])
        ->and(chainEvents($a, 'proposal.settled'))->toBe([]);
});

it('když druhý krok neprojde, první platí a má krok deníku, návrh je failed s důvodem a parťák se nad ním zamyslí', function () {
    [$a, $room, $approval] = approvedChain(false, true);

    // Třetí běh dá podnětům i vyřízení z druhého běhu, ať je konzument v pořadí kdekoli.
    runChainExecutor();
    runChainExecutor();
    runChainExecutor();
    $firstOk = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command")->value('outcome'));
    $cued = CompanyContext::run($a->id, fn () => AssistantCue::query()->where('subject_type', 'room')->where('subject_id', $room)->exists());

    expect(chainKeys())->toHaveCount(2)
        ->and($firstOk)->toBe(Outcome::Ok->value)
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'did', 'discarded'])
        ->and(chainSteps($a)[1]['deferred_command'])->toBe(ChainStepCommand::NAME)
        ->and(chainSteps($a)[1]['result'])->toEqual(['outcome' => 'ok', 'reason' => null, 'step' => 0])
        ->and(chainSteps($a)[2]['result'])->toEqual(['outcome' => Outcome::Rejected->value, 'reason' => 'Testovací příkaz odmítnut.', 'step' => 1])
        ->and(array_column(chainEvents($a, 'proposal.settled'), 'outcome'))->toBe(['failed'])
        ->and($cued)->toBeTrue();
});

it('když první krok neprojde, druhý se neprovede a návrh je failed', function () {
    [$a, , $approval] = approvedChain(true, false);

    runChainExecutor();
    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command"])
        ->and(chainEvents($a, 'proposal.command_step_executed'))->toBe([])
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(chainSteps($a)[1]['result'])->toEqual(['outcome' => Outcome::Rejected->value, 'reason' => 'Testovací příkaz odmítnut.', 'step' => 0])
        ->and(array_column(chainEvents($a, 'proposal.settled'), 'outcome'))->toBe(['failed']);
});

it('výjimka v druhém kroku vrátí jen jeho transakci: první krok platí a po opakování se návrh vyřídí jednou', function () {
    Exceptions::fake();
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room, ['type' => ChainCommand::NAME, 'input' => ['steps' => [
        ['type' => ChainStepCommand::NAME, 'input' => []], ['type' => ChainStepCommand::NAME, 'input' => ['throw_once' => true]],
    ]]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runChainExecutor();
    runChainExecutor();
    $afterThrow = [chainInvocation($a, "proposal:{$approval}:command:1"), array_column(chainSteps($a), 'kind'), chainEvents($a, 'proposal.settled')];
    DB::connection(Connections::OWNER)->update("update event_consumer_blocks set retry_at = now() - interval '1 second' where consumer = 'proposals.executor'");
    runChainExecutor();
    runChainExecutor();

    expect($afterThrow)->toBe([null, ['proposed', 'did'], []])
        ->and(chainInvocation($a, "proposal:{$approval}:command"))->not->toBeNull()
        ->and(array_column(chainSteps($a), 'kind'))->toBe(['proposed', 'did', 'did'])
        ->and(array_column(chainEvents($a, 'proposal.settled'), 'outcome'))->toBe(['approved']);
});

it('krok příkazu mimo rozsah řetězu je porušený invariant, ne tiché vyřízení', function () {
    [$a, , $approval] = approvedChain(false, false);
    runChainExecutor();
    $event = chainStoredEvent($a, 'proposal.command_step_executed');
    $beyond = new StoredEvent($event->id, $event->companyId, $event->seq, $event->type, $event->version, $event->aggregateType, $event->aggregateId, $event->actorKind, $event->actorId, $event->causationId, $event->occurredAt, $event->localDate, ['step' => 1], (fn () => $this->eventType)->call($event));

    expect(fn () => CompanyContext::run($a->id, fn () => app(ProposalExecutor::class)->handle($beyond)))
        ->toThrow(LogicException::class, "Návrh {$approval} nemá krok příkazu 2.");
});

it('záznam kroku příkazu nad vyřízeným návrhem událost nezapíše', function () {
    [$a, , $approval] = approvedChain(false, false);
    runChainExecutor();
    runChainExecutor();
    runChainExecutor();

    $result = CompanyActions::run($a, new RecordCommandStep($approval, 0), "proposal:{$approval}:command:0:late");

    expect($result->ok())->toBeTrue()
        ->and(chainEvents($a, 'proposal.command_step_executed'))->toBe([['step' => 0]]);
});

it('návrh s jedním příkazem běží jako dřív: jeden klíč, bez proposal.command_step_executed a krok deníku bez pořadí', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runChainExecutor();
    runChainExecutor();

    expect(chainKeys())->toBe(["proposal:{$approval}:command"])
        ->and(chainEvents($a, 'proposal.command_step_executed'))->toBe([])
        ->and(chainSteps($a)[1]['result'])->toEqual(['outcome' => 'ok', 'reason' => null])
        ->and(array_column(chainEvents($a, 'proposal.settled'), 'outcome'))->toBe(['approved']);
});

it('řetěz se sám neprovede: kroky provádí jen exekutor', function () {
    [$a] = Companies::two();
    $command = new ApprovedCommand($a->id, 'user', 'proposal', 'hash', new SubjectRef('room', 'room'), chainOf(false, false)['input'], [], 'key', null);

    $result = app(ChainCommand::class)->execute(Actor::system($a->id), $command);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toBe(['code' => 'stepwise_command']);
});
