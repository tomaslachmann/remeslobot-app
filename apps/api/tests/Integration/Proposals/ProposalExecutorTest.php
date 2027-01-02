<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Proposals\TestCommand;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

// Exekutor je konzument logu: vidí jen commitnuté události, proto bez obalující transakce.
uses(CleanDatabase::class);

beforeEach(fn () => Proposals::registerTestModules());

function runProposalExecutor(): void
{
    app(EventConsumers::class)->run();
}

/**
 * @return list<array{kind: string, proposal_id: string|null, deferred_command: string|null, result: mixed, action_invocation_id: string|null}>
 */
function proposalSteps(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->orderBy('created_at')->get()
        ->map(fn (AssistantStep $step) => [
            'kind' => $step->kind->value,
            'proposal_id' => $step->proposal_id,
            'deferred_command' => $step->deferred_command,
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
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);

    runProposalExecutor();
    runProposalExecutor();

    expect(proposalSteps($a))->toBe([['kind' => 'proposed', 'proposal_id' => $question, 'deferred_command' => null, 'result' => null, 'action_invocation_id' => null]])
        ->and(settledInRoom($a))->toBe([]);
});

it('po schválení provede exekutor odložený příkaz za aktéra, kterého zvolil modul, zapíše „udělal“ a vloží do místnosti událost', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room);
    $user = Proposals::tradesman($a);
    Proposals::answer($a, $user, $approval, ['decision' => 'approve']);

    runProposalExecutor();
    runProposalExecutor();
    $steps = proposalSteps($a);
    $invocation = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $steps[1]['action_invocation_id'])->first());

    $proposal = Proposals::load($a, $approval);

    expect(TestCommand::$executed)->toHaveCount(1)
        ->and(TestCommand::$executed[0]['actor'])->kind->toBe(ActorKind::Tradesman)->id->toBe($user)
        // Schválený odložený příkaz má strop verdiktu výslovně (#344), ne od brány.
        ->and(TestCommand::$executed[0]['actor']->ceiling)->toEqual(VerdictCeiling::explicit())
        ->and(TestCommand::$executed[0]['command'])
        ->companyId->toBe($a->id)->approvedBy->toBe($user)->proposalId->toBe($approval)->payloadHash->toBe($proposal->payload_hash)
        ->idempotencyKey->toBe("proposal:{$approval}:command")
        ->and(TestCommand::$executed[0]['command']->subject)->type->toBe('room')->id->toBe($room)
        ->and(array_column($steps, 'kind'))->toBe(['proposed', 'did'])
        ->and($steps[1])->toMatchArray(['proposal_id' => $approval, 'deferred_command' => 'test_command', 'result' => ['outcome' => 'ok', 'reason' => null]])
        ->and($invocation->actor_id)->toBe($user)
        ->and(settledInRoom($a))->toBe([['outcome' => 'approved', 'step_id' => stepIdOfKind($a, 'did'), 'subject_id' => $room]])
        ->and(Proposals::load($a, $approval))->outcome->toBe(SettlementOutcome::Approved)->settled_at->not->toBeNull();
});

it('odmítnutý odložený příkaz je v deníku „zahodil“ s důvodem a v místnosti „neprovedeno“', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room, ['type' => 'test_command', 'input' => ['fail' => true]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runProposalExecutor();

    expect(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(proposalSteps($a)[1]['result'])->toEqual(['outcome' => Outcome::Rejected->value, 'reason' => 'Testovací příkaz odmítnut.'])
        ->and(settledInRoom($a)[0]['outcome'])->toBe('failed')
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed);
});

it('zamítnutí nic neprovede: krok „zahodil“ a v místnosti „zamítnuto“', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'decline']);

    runProposalExecutor();

    expect(TestCommand::$executed)->toBe([])
        ->and(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(settledInRoom($a))->toBe([['outcome' => 'declined', 'step_id' => stepIdOfKind($a, 'discarded'), 'subject_id' => $room]]);
});

it('odpověď na otázku je čin řemeslníka: bez kroku, jen událost v místnosti', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);
    Proposals::answer($a, Proposals::tradesman($a), $question, ['text' => 'V pátek po obědě.']);

    runProposalExecutor();

    expect(array_column(proposalSteps($a), 'kind'))->toBe(['proposed'])
        ->and(settledInRoom($a))->toBe([['outcome' => 'answered', 'step_id' => null, 'subject_id' => $room]]);
});

it('stažený návrh je v deníku „zahodil“ a v místnosti „staženo“', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);
    app(DomainProposals::class)->withdraw(Actor::assistant($a->id), $question, 'withdraw-1');

    runProposalExecutor();

    expect(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'discarded'])
        ->and(settledInRoom($a)[0]['outcome'])->toBe('withdrawn');
});

it('schválená odpověď zákazníkovi jde za parťáka do místnosti návrhu se schvalujícím; původ z obsahu bez tahu, který ho dovolí, je assistant', function (InitiatedBy $initiatedBy) {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    Proposals::room($a, '+420777000111');
    $reply = ['text' => 'Můžu v pátek.'];
    $approval = Proposals::approval($a, $room, ['type' => 'customer_reply', 'input' => ['initiated_by' => $initiatedBy->value, 'reply' => $reply, 'reply_to_input_id' => null]]);
    $user = Proposals::tradesman($a);
    Proposals::answer($a, $user, $approval, ['decision' => 'approve']);

    runProposalExecutor();

    $sent = RecordingOutbound::$sent;
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message'])->initiatedBy->toBe(InitiatedBy::Assistant)->roomId->toBe($room)->channel->toBe('sms')
        ->and($sent[0]['message']->content)->toBeInstanceOf(ApprovedReply::class)->reply->toEqual($reply)
        ->proposalId->toBe($approval)->approvedBy->toBe($user)
        ->and($sent[0]['actor'])->kind->toBe(ActorKind::Assistant)->companyId->toBe($a->id)->id->toBeNull()
        ->and($sent[0]['actor']->ceiling)->toEqual(VerdictCeiling::explicit())
        ->and(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'did'])
        ->and(proposalSteps($a)[1]['deferred_command'])->toBe('customer_reply');
})->with(InitiatedBy::cases());

it('karta bez tahu s napsaným textem: původ `tradesman` nedokládá, odejde jako assistant (#1281)', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $input = ['initiated_by' => InitiatedBy::Tradesman->value, 'reply' => ['text' => 'Můžu v pátek.'], 'reply_to_input_id' => null];
    $approval = Proposals::id(Proposals::send($a, new RaiseProposal('approval', 'room', $room, ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => $input]], 'bez-tahu', about: About::card())));
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runProposalExecutor();

    expect(array_map(fn (array $sent) => $sent['message']->initiatedBy, RecordingOutbound::$sent))->toBe([InitiatedBy::Assistant]);
});

it('schválená odpověď na vzkaz z hovoru jde SMS na číslo volajícího, ne kanálem hovoru (ADR 0036)', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $call = Rooms::receive($a, new IncomingMessage('phone', 'telnyx', (string) Str::uuid7(), 'Vzkaz: ozvěte se.', senderAddress: '+420777123456'));
    $approval = Proposals::approval($a, $room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $call->messageId]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runProposalExecutor();

    expect($call->roomId)->toBe($room)
        ->and(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::$sent[0]['message']->channel)->toBe('sms');
});

it('schválená odpověď jde kanálem vstupu, na který odpovídá, ne kanálem poslední příchozí zprávy', function () {
    [$a] = Companies::two();
    $sms = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    $email = Rooms::receive($a, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Posílám fotku.', senderAddress: 'novak@example.cz', roomPersonId: $sms->senderPersonId));
    $approval = Proposals::approval($a, (string) $sms->roomId, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $sms->messageId]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    runProposalExecutor();

    expect($email->roomId)->toBe($sms->roomId)
        ->and(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::$sent[0]['message']->channel)->toBe('sms');
});

it('odpověď na vstup jiné místnosti nebo na odchozí zprávu návrh odmítne, ne až provedení', function () {
    [$a] = Companies::two();
    $sms = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    $other = Rooms::sms($a, '+420777000111', 'Jiný zákazník.');
    $reply = fn (string $inputId) => Proposals::send($a, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $inputId,
    ]]], (string) $sms->roomId));
    $outbound = RecordingOutbound::write($a, (string) $sms->roomId);

    expect($reply((string) $other->messageId)->data['code'])->toBe('invalid_payload')
        ->and($reply($outbound)->data['code'])->toBe('invalid_payload')
        ->and($reply((string) Str::uuid7())->data['code'])->toBe('invalid_payload')
        ->and(People::count($a, 'proposals'))->toBe(0);
});

it('když zprávy místnosti zmizely (výmaz člověka), návrh odpovědi skončí failed s kódem a exekutor jede dál pro další firmy (PROBE 12)', function (bool $replyToInput, string $code, string $reason) {
    [$a, $b] = Companies::two();
    $gone = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    $approval = Proposals::approval($a, (string) $gone->roomId, ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $replyToInput ? $gone->messageId : null,
    ]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);
    $other = Rooms::sms($b, '+420777000111', 'Prosím o termín.');
    $otherApproval = Proposals::approval($b, (string) $other->roomId, ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $other->messageId,
    ]]);
    Proposals::answer($b, Proposals::tradesman($b), $otherApproval, ['decision' => 'approve']);
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $gone->roomId)->delete();

    runProposalExecutor();
    $steps = proposalSteps($a);
    $invocation = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $steps[1]['action_invocation_id'])->first());

    expect(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(array_column($steps, 'kind'))->toBe(['proposed', 'discarded'])
        ->and($steps[1]['result']['outcome'])->toBe(Outcome::Rejected->value)
        ->and(json_decode($invocation->result, true)['code'])->toBe($code)
        ->and($steps[1]['result']['reason'])->toBe($reason)
        ->and(Proposals::load($b, $otherApproval)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::$sent[0]['message'])->roomId->toBe($other->roomId)->channel->toBe('sms');
})->with([
    'vstup, na který odpověď odpovídá, zmizel' => [true, 'input_gone', 'Zpráva od zákazníka, na kterou odpověď navazovala, už tu není.'],
    'místnost bez příchozí zprávy' => [false, 'no_reply_channel', 'Zákazníkovi není kam napsat, žádná jeho zpráva tu není.'],
]);

it('peněžní příkaz běží za řemeslníka a jeho vnitřní akce ověří stejný podpis souhlasu', function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $approval = Proposals::approval($a, $room, ['type' => 'test_money', 'input' => []]);
    $hash = Proposals::load($a, $approval)->payload_hash;
    Proposals::answer($a, $user, $approval, ['decision' => 'approve'], new DeviceSignature($hash, 'valid'));

    runProposalExecutor();
    $message = ProposalSignature::message($a->id, $approval, $hash, ['decision' => 'approve']);
    $invocation = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command")->first());

    expect(AcceptSignatures::$messages)->toBe([$message, $message])
        ->and($invocation)->outcome->toBe('ok')->actor_kind->toBe('tradesman')->actor_id->toBe($user)
        ->and(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'did'])
        ->and(settledInRoom($a)[0]['outcome'])->toBe('approved');
});

it('příkaz nad daty uživatele běží za uživatele, který souhlasil, a krok firmy na jeho záznam neodkazuje', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $approval = Proposals::approval($a, $room, ['type' => 'test_rename_user', 'input' => ['name' => 'Pepa Novák']]);
    Proposals::answer($a, $user, $approval, ['decision' => 'approve']);

    runProposalExecutor();
    $invocation = UserContext::run($user, fn () => DB::table('user_action_invocations')->where('idempotency_key', "proposal:{$approval}:command")->first());

    expect(DB::connection(Connections::OWNER)->table('users')->where('id', $user)->value('name'))->toBe('Pepa Novák')
        ->and($invocation)->user_id->toBe($user)->actor_kind->toBe('user')
        ->and(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'did'])
        ->and(proposalSteps($a)[1])->toMatchArray(['deferred_command' => 'test_rename_user', 'action_invocation_id' => null])
        ->and(settledInRoom($a)[0]['outcome'])->toBe('approved');
});

it('výjimka v příkazu vrátí celé vyřízení; další běh provede příkaz právě jednou', function () {
    Exceptions::fake();
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $approval = Proposals::approval($a, $room, ['type' => 'test_command', 'input' => ['throw_once' => true]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);
    $commandRuns = fn () => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$approval}:command")->count());

    runProposalExecutor();
    $afterFailure = [$commandRuns(), array_column(proposalSteps($a), 'kind'), settledInRoom($a), Proposals::load($a, $approval)->settled_at];
    DB::connection(Connections::OWNER)->update("update event_consumer_blocks set retry_at = now() - interval '1 second' where consumer = 'proposals.executor'");
    runProposalExecutor();
    runProposalExecutor();

    expect($afterFailure)->toBe([0, ['proposed'], [], null])
        ->and(TestCommand::$executed)->toHaveCount(2)
        ->and($commandRuns())->toBe(1)
        ->and(array_column(proposalSteps($a), 'kind'))->toBe(['proposed', 'did'])
        ->and(settledInRoom($a))->toHaveCount(1);
});

function stepIdOfKind(Company $company, string $kind): ?string
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->where('kind', $kind)->value('id'));
}
