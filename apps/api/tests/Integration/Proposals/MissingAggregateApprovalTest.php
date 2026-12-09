<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Execution\MissingAggregateRejection;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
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

    expect(TestCommand::$executed)->toHaveCount(1)
        ->and(Proposals::load($a, $approval)->settled_at)->toBeNull()
        ->and(array_column(missingAggregateSteps($a), 'kind'))->toBe(['proposed'])
        ->and(executorBlocks())->toBe(1);
});

it('karta faktury a dobropisu po zahozeném konceptu má větu svého příkazu a odkaz na zapsané odmítnutí (#1872)', function (string $command, string $reason) {
    $recorded = new Result(Outcome::Rejected, 'invocation-1', ['code' => 'not_found'], 'Záznam neexistuje nebo patří jiné firmě.');

    $result = MissingAggregateRejection::of(app($command), fn () => throw new RejectedMissingAggregate($recorded, new ModelNotFoundException));

    expect($result)->toEqual(new Result(Outcome::Rejected, 'invocation-1', ['code' => 'invalid_payload'], $reason));
})->with([
    'faktura' => [IssueInvoiceCommand::class, 'Koncept faktury neexistuje.'],
    'dobropis' => [IssueCreditNoteCommand::class, 'Koncept dobropisu neexistuje.'],
]);
