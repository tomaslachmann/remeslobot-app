<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplies;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\RecordingReplies;
use Tests\Support\Proposals\TestCommand;

// Exekutor je konzument logu: vidí jen commitnuté události, proto bez obalující transakce.
uses(CistaDatabaze::class);

beforeEach(fn () => Proposals::registerTestModules());

function runProposalExecutor(): void
{
    app(EventConsumers::class)->run();
}

/**
 * @return list<array{kind: string, proposal_id: string|null, command_type: string|null, result: mixed, action_invocation_id: string|null}>
 */
function proposalSteps(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->orderBy('created_at')->get()
        ->map(fn (AssistantStep $step) => [
            'kind' => $step->kind->value,
            'proposal_id' => $step->proposal_id,
            'command_type' => $step->command_type,
            'result' => $step->result,
            'action_invocation_id' => $step->action_invocation_id,
        ])->all());
}

/**
 * @return list<array<string, mixed>>
 */
function settledInRoom(Company $company): array
{
    return array_column(People::events($company, 'proposal.settled'), 'payload');
}

it('vznik návrhu se zapíše do deníku jako „navrhl“, i po opakovaném zpracování jednou', function () {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);

    runProposalExecutor();
    runProposalExecutor();

    expect(proposalSteps($a))->toBe([['kind' => 'proposed', 'proposal_id' => $question, 'command_type' => null, 'result' => null, 'action_invocation_id' => null]])
        ->and(settledInRoom($a))->toBe([]);
});

it('po schválení provede exekutor odložený příkaz za řemeslníka, zapíše „udělal“ a vloží do místnosti událost', function () {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room);
    $user = Proposals::tradesman($a);
    Proposals::answer($a, $user, $approval, ['decision' => 'approve']);

    runProposalExecutor();
    runProposalExecutor();
    $steps = proposalSteps($a);
    $invocation = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $steps[1]['action_invocation_id'])->first());

    expect(TestCommand::$executed)->toHaveCount(1)
        ->and(TestCommand::$executed[0]->actor->kind)->toBe(ActorKind::Tradesman)
        ->and(TestCommand::$executed[0]->actor->id)->toBe($user)
        ->and(TestCommand::$executed[0]->idempotencyKey)->toBe("proposal:{$approval}:command")
        ->and(array_column($steps, 'kind'))->toBe(['proposed', 'did'])
        ->and($steps[1])->toMatchArray(['proposal_id' => $approval, 'command_type' => 'test_command', 'result' => ['outcome' => 'ok', 'reason' => null]])
        ->and($invocation->actor_id)->toBe($user)
        ->and(settledInRoom($a))->toBe([['outcome' => 'approved', 'step_id' => stepIdOfKind($a, 'did'), 'subject_id' => $room]])
        ->and(Proposals::load($a, $approval))->outcome->toBe(SettlementOutcome::Approved)->settled_at->not->toBeNull();
});

it('odmítnutý odložený příkaz je v deníku „zahodil“ s důvodem', function () {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room, ['type' => 'test_command', 'input' => ['fail' => true]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runProposalExecutor();

    expect(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(proposalSteps($a)[1]['result'])->toEqual(['outcome' => Outcome::Rejected->value, 'reason' => 'Testovací příkaz odmítnut.'])
        ->and(settledInRoom($a)[0]['outcome'])->toBe('approved');
});

it('zamítnutí nic neprovede: krok „zahodil“ a v místnosti „zamítnuto“', function () {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'decline']);

    runProposalExecutor();

    expect(TestCommand::$executed)->toBe([])
        ->and(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(settledInRoom($a))->toBe([['outcome' => 'declined', 'step_id' => stepIdOfKind($a, 'discarded'), 'subject_id' => $room]]);
});

it('odpověď na otázku je čin řemeslníka: bez kroku, jen událost v místnosti', function () {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);
    Proposals::answer($a, Proposals::tradesman($a), $question, ['text' => 'V pátek po obědě.']);

    runProposalExecutor();

    expect(array_column(proposalSteps($a), 'kind'))->toBe(['proposed'])
        ->and(settledInRoom($a))->toBe([['outcome' => 'answered', 'step_id' => null, 'subject_id' => $room]]);
});

it('stažený návrh je v deníku „zahodil“ a v místnosti „staženo“', function () {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);
    app(DomainProposals::class)->withdraw(Actor::assistant($a->id), $question, 'withdraw-1');

    runProposalExecutor();

    expect(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(settledInRoom($a)[0]['outcome'])->toBe('withdrawn');
});

it('schválená odpověď zákazníkovi předá odchozí zprávě initiated_by určené při vzniku návrhu beze změny', function (InitiatedBy $initiatedBy) {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $reply = ['claims' => [['kind' => 'slot', 'id' => 'slot-1']], 'text' => 'Můžu v pátek v {claim:0}.'];
    $approval = Proposals::approval($a, $room, ['type' => 'customer_reply', 'input' => ['room_id' => $room, 'initiated_by' => $initiatedBy->value, 'reply' => $reply]]);
    $user = Proposals::tradesman($a);
    Proposals::answer($a, $user, $approval, ['decision' => 'approve']);

    runProposalExecutor();

    expect(RecordingReplies::$sent)->toHaveCount(1)
        ->and(RecordingReplies::$sent[0]['reply'])->initiatedBy->toBe($initiatedBy)->roomId->toBe($room)->reply->toEqual($reply)->proposalId->toBe($approval)
        ->and(RecordingReplies::$sent[0]['actor']->id)->toBe($user)
        ->and(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'did'])
        ->and(proposalSteps($a)[1]['command_type'])->toBe('customer_reply');
})->with(InitiatedBy::cases());

it('bez odchozích zpráv (#36) návrh odpovědi zákazníkovi nevznikne', function () {
    app()->offsetUnset(CustomerReplies::class);
    [$a] = Firmy::dve();
    $room = Proposals::room($a);

    $result = Proposals::send($a, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => [
        'room_id' => $room, 'initiated_by' => 'assistant', 'reply' => [],
    ]]], $room));

    expect($result->data['code'])->toBe('command_unavailable')
        ->and(People::count($a, 'proposals'))->toBe(0);
});

function stepIdOfKind(Company $company, string $kind): ?string
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->where('kind', $kind)->value('id'));
}
