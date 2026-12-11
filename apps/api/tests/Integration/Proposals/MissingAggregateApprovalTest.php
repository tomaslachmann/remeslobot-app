<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\Internal\ConsumerFailed;
use App\Domain\Events\StoredEvent;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Execution\MissingAggregateRejection;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\ChainStepCommand;
use Tests\Support\Proposals\TestCommand;

/*
 * Schválení karty, jejíž agregát mezitím zmizel, skončí čistě na jednom místě v exekutoru (#1874): karta `failed`
 * s odmítnutím ze záznamu příkazu, nic se neprovede a konzument se neopakuje. `ModelNotFoundException` mimo akci
 * příkazu je chyba programu a opakuje se dál, stejně jako přechodná chyba (ProposalExecutorTest, `throw_once`).
 * Exekutor je konzument logu, proto se skutečným commitem.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
});

function executorBlocks(): int
{
    return DB::connection(Connections::OWNER)->table('event_consumer_blocks')->where('consumer', 'proposals.executor')->count();
}

/** @return list<array{kind: string, result: mixed}> */
function missingAggregateSteps(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->orderBy('created_at')->get()
        ->map(fn (AssistantStep $step) => ['kind' => $step->kind->value, 'result' => $step->result])->all());
}

function deletePriceListItem(string $id): void
{
    DB::connection(Connections::OWNER)->table('price_list_items')->where('id', $id)->delete();
}

it('schválení karty, jejíž položka ceníku zmizela, skončí failed s obecným odmítnutím a exekutor neopakuje', function (string $command) {
    [$a] = Companies::two();
    $confirmed = $command === 'change_price_list_item_price';
    $id = $confirmed ? PriceList::confirmedItem($a) : PriceList::item($a);
    $input = $confirmed
        ? ['type' => $command, 'input' => ['item_id' => $id, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => PriceListItemOrigin::Dictation->value]]
        : PriceList::confirmCommand($id, null);
    $approval = Proposals::approval($a, Proposals::room($a), $input, text: null);
    deletePriceListItem($id);
    $events = fn () => [count(CompanyActions::events($a, 'price_list_item.price_changed')), count(CompanyActions::events($a, 'price_list_item.confirmed'))];
    $before = $events();

    PriceList::approveSigned($a, $approval);
    $steps = missingAggregateSteps($a);
    $invocation = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command")->first());

    expect(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(array_column($steps, 'kind'))->toBe(['proposed', 'discarded'])
        ->and($steps[1]['result'])->toEqual(['outcome' => 'rejected', 'reason' => 'Záznam neexistuje nebo patří jiné firmě.'])
        ->and($invocation)->outcome->toBe('rejected')
        ->and(json_decode($invocation->result, true)['code'])->toBe('not_found')
        ->and($events())->toBe($before)
        ->and(executorBlocks())->toBe(0);
})->with(['změna ceny' => 'change_price_list_item_price', 'potvrzení položky' => 'confirm_price_list_item']);

it('ModelNotFoundException mimo akci příkazu karta nezakryje: vyřízení se vrátí a konzument opakuje', function () {
    Exceptions::fake();
    [$a] = Companies::two();
    $approval = Proposals::approval($a, Proposals::room($a), ['type' => 'test_command', 'input' => ['lookup_missing' => true]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    app(EventConsumers::class)->run();

    // Ven projde právě holá ModelNotFoundException (ne jiná chyba z obalu a ne RejectedMissingAggregate).
    Exceptions::assertReported(fn (ConsumerFailed $e) => $e->getPrevious() instanceof ModelNotFoundException && ! $e->getPrevious() instanceof RejectedMissingAggregate);
    Exceptions::assertReportedCount(1);
    expect(TestCommand::$executed)->toHaveCount(1)
        ->and(Proposals::load($a, $approval)->settled_at)->toBeNull()
        ->and(array_column(missingAggregateSteps($a), 'kind'))->toBe(['proposed'])
        ->and(executorBlocks())->toBe(1);
});

it('vlastní větu dá příkaz dokladu jen pro svůj zmizelý koncept, pro jiný záznam platí zapsané obecné odmítnutí (#1872)', function (string $command, string $reason, string $model, bool $sameId) {
    $draft = '0193a3c4-0000-7000-8000-000000000001';
    $recorded = new Result(Outcome::Rejected, 'invocation-1', ['code' => 'not_found'], 'Záznam neexistuje nebo patří jiné firmě.');
    $approved = new ApprovedCommand('company', 'user', 'proposal', 'hash', new SubjectRef('room', 'room'), ['document_id' => $draft], [], 'proposal:proposal:command', null);
    $missing = new RejectedMissingAggregate($recorded, (new ModelNotFoundException)->setModel($model, [$sameId ? strtoupper($draft) : '0193a3c4-0000-7000-8000-000000000002']));

    $result = MissingAggregateRejection::of(app($command), $approved, fn () => throw $missing);

    expect($result)->toEqual($model === Document::class && $sameId ? new Result(Outcome::Rejected, null, ['code' => 'invalid_payload'], $reason) : new Result(Outcome::Rejected, null, ['code' => 'not_found'], 'Záznam neexistuje nebo patří jiné firmě.'));
})->with([
    'faktura' => [IssueInvoiceCommand::class, 'Koncept faktury neexistuje.'],
    'dobropis' => [IssueCreditNoteCommand::class, 'Koncept dobropisu neexistuje.'],
])->with([
    'zmizel koncept karty' => [Document::class, true],
    'zmizel jiný doklad' => [Document::class, false],
    'zmizel jiný záznam' => [Company::class, true],
]);

function missingAggregateEvent(Company $company, string $type): StoredEvent
{
    return CompanyContext::run($company->id, function () use ($type) {
        $id = DB::table('domain_events')->where('type', $type)->value('id');

        return is_string($id) ? app(EventLog::class)->findById($id) : null;
    }) ?? throw new LogicException("Událost {$type} v logu není.");
}

it('zmizelý agregát ve 2. kroku řetězu: karta failed s krokem 1, zápis 1. kroku platí; opakované doručení nic nového nezapíše', function () {
    ChainStepCommand::register();
    Queue::fake();
    [$a] = Companies::two();
    $chain = ['type' => ChainCommand::NAME, 'input' => ['steps' => [['type' => ChainStepCommand::NAME, 'input' => []], ['type' => ChainStepCommand::NAME, 'input' => ['missing_aggregate' => true]]]]];
    $approval = Proposals::approval($a, Proposals::room($a), $chain);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);
    $outcomes = fn (string $key) => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', $key)->pluck('outcome')->all());

    // Každý krok příkazu ve vlastním běhu konzumenta.
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    $settled = fn () => [missingAggregateSteps($a), count(People::events($a, 'proposal.settled')), Proposals::load($a, $approval)->outcome];
    $first = $settled();
    CompanyContext::run($a->id, fn () => app(ProposalExecutor::class)->handle(missingAggregateEvent($a, 'proposal.command_step_executed')));
    app(EventConsumers::class)->run();

    expect($first[2])->toBe(SettlementOutcome::Failed)
        ->and(array_column($first[0], 'kind'))->toBe(['proposed', 'did', 'discarded'])
        ->and($first[0][2]['result'])->toEqual(['outcome' => 'rejected', 'reason' => 'Záznam neexistuje nebo patří jiné firmě.', 'step' => 1])
        ->and($outcomes("proposal:{$approval}:command"))->toBe(['ok'])
        ->and($first[1])->toBe(1)
        ->and(executorBlocks())->toBe(0)
        ->and($settled())->toEqual($first)
        ->and($outcomes("proposal:{$approval}:command"))->toBe(['ok']);
});
