<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\FollowUp\UndeliveredFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Odolnost navazujícího tahu po zavření předání (#731; zakladatel 8. 11. 2026: „Bára mu odpoví (Recommended)“, cena
 * a termín přes kartu, dokud není #58; sleva je cena, rozhodnutí manažera). Přes šev: tah řemeslníka
 * s `close_handoff`, konzumenti událostí, job tahu pro zákazníka s fake modelem.
 * Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    // Konzumenti začínají od chvíle, kdy poprvé běží (StartFrom::Now): tady si založí kurzor.
    app(EventConsumers::class)->run();
});

it('po pádu uprostřed se navazující tah obnoví: model se neptá znovu a zákazník dostane jednu odpověď', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();
    Turns::breakInserts('assistant_turn_steps', 'gate_decision');

    expect(fn () => FollowUpTurns::run($job, [ReplyTurns::call('Řemeslník se ozve.')]))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $model = FollowUpTurns::run($job, [ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník se ozve.'])
        ->and(FollowUpTurns::turns($company))->toHaveCount(1)
        ->and(FollowUpTurns::turns($company)[0]->state)->toBe('done')
        ->and($model->prompts())->toHaveCount(1);
});

it('běží jiný tah: job ho dokončí a navazující tah zkusí znovu', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    $input = Rooms::sms($company, '+420602111222', 'A kdy?');
    app(TurnJournal::class)->start($company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');

    FollowUpTurns::run(FollowUpTurns::job(), [Reply::withText('Předám.'), ReplyTurns::forcedFails()]);

    expect(FollowUpTurns::turns($company))->toBe([])
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(2);

    FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)->last(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::turns($company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($company, $room))->toContain('Řemeslník se ozve.')
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(2);
});

it('job spadne na cizím tahu: uklidí se cizí tah a navazující tah zkusí další kolo', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    $input = Rooms::sms($company, '+420602111222', 'A kdy?');
    $foreign = app(TurnJournal::class)->start($company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');
    $job = FollowUpTurns::job();

    expect(fn () => FollowUpTurns::run($job, []))->toThrow(TurnFailed::class);
    $job->failed(new TurnFailed($foreign->id, 1, new LogicException('Model spadl.')));

    Queue::assertPushed(RecoverAssistantTurn::class, fn (RecoverAssistantTurn $recover) => $recover->turnId === $foreign->id && $recover->attempt === 1);
    expect(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $next) => $next->proposalId === $job->proposalId && $next->round === 1))->toHaveCount(1)
        ->and(FollowUpTurns::turns($company))->toBe([]);
});

it('selže navazující tah, který už vznikl: uklidí ho běžný úklid a job se znovu neposílá', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();
    app(CustomerFollowUp::class)->start($company->id, AssistantMode::Customer, 'room', $room, $handoff);

    $job->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));

    Queue::assertPushed(RecoverAssistantTurn::class, fn (RecoverAssistantTurn $recover) => $recover->turnId === null);
    expect(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1);
});

it('po vyčerpání kol řemeslník dostane pravdu a v logu je critical', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    Log::spy();
    $last = new RunFollowUpTurn($company->id, 'room', $room, AssistantMode::Customer, $handoff, RecoverAssistantTurn::ROUNDS);

    $model = FollowUpTurns::run($last, []);

    expect($model->prompts())->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::turns($company)[0]->error)->toBe('not_started')
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse();
    Log::shouldHaveReceived('critical')->atLeast()->once();
});

it('na stropu kol běží cizí tah: dokončí se a řemeslník dostane předání', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    $input = Rooms::sms($company, '+420602111222', 'A kdy?');
    $foreign = app(TurnJournal::class)->start($company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');
    $last = new RunFollowUpTurn($company->id, 'room', $room, AssistantMode::Customer, $handoff, RecoverAssistantTurn::ROUNDS);

    FollowUpTurns::run($last, [ReplyTurns::call('Hned se na to podívám.'), ReplyTurns::checkPasses()]);

    $follow = FollowUpTurns::turns($company)[0];
    $states = array_column(Turns::all($company), 'state', 'id');
    expect($states[$foreign->id])->toBe('done')
        ->and($follow->error)->toBe('not_started')
        ->and(Turns::handoffs($company)[1]['turn_id'])->toBe($follow->id)
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse();
});

it('na stropu kol cizí tah selže: skončí zálohou a předání přijde i tak', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    $input = Rooms::sms($company, '+420602111222', 'A kdy?');
    $foreign = app(TurnJournal::class)->start($company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');
    $last = new RunFollowUpTurn($company->id, 'room', $room, AssistantMode::Customer, $handoff, RecoverAssistantTurn::ROUNDS);

    FollowUpTurns::run($last, []);

    $errors = array_column(Turns::all($company), 'error', 'id');
    $notified = array_column(array_column(Turns::handoffs($company), 'payload'), 'customer_notified', null);
    expect($errors[$foreign->id])->toBe('retries_exhausted')
        ->and(FollowUpTurns::turns($company)[0]->error)->toBe('not_started')
        ->and(end($notified))->toBeFalse();
});

it('stažená odpověď navazujícího tahu: řemeslník dostane předání do vrácené místnosti a nový tah nevznikne', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'));
    $handoff = FollowUpTurns::handoff($company, (string) $source->roomId);
    CompanyActions::run($company, new AssignRoom($source->roomId, People::create($company, 'Jana', '+420731000111')));
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);
    app(EventConsumers::class)->run();
    $follow = FollowUpTurns::turns($company)[0];

    expect(CompanyActions::run($company, new UnassignRoom($source->roomId), actor: $this->scene->tradesman())->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    $last = Turns::handoffs($company)[1];
    expect(Turns::handoffs($company))->toHaveCount(2)
        ->and($last['turn_id'])->toBe($follow->id)
        ->and($last['payload']['customer_notified'])->toBeFalse()
        ->and($last['payload']['last_input_id'])->toBe($follow->last_input_id)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->where('turn_id', $follow->id)->value('subject_id')))->toBe($source->roomId)
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1);

    $model = FakeModel::swap([]);
    expect(Turns::run($company, $source->roomId))->toBeFalse()
        ->and($model->prompts())->toBe([])
        ->and(FollowUpTurns::turns($company))->toHaveCount(1);
});

it('předání o nedoručeném vzkazu z tahu nad vrácenou zprávou po vrácení zůstane řemeslníkovi', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'));
    $target = (string) CompanyActions::run($company, new AssignRoom($source->roomId, People::create($company, 'Jana', '+420731000111')))->data['room_id'];
    expect(Rooms::receive($company, new IncomingMessage('sms', 'test', 'later', 'Tak jak to bude?', conversationKey: 'test'))->roomId)->toBe($target);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $target), FollowUpTurns::PLAIN);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);
    app(EventConsumers::class)->run();
    $follow = FollowUpTurns::turns($company)[0];

    expect(CompanyActions::run($company, new UnassignRoom($source->roomId), actor: $this->scene->tradesman())->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    $card = CompanyContext::run($company->id, fn () => Proposal::query()->where('turn_id', $follow->id)->where('type', 'question')->sole());
    $notices = CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'notice')->get()->map(fn (Proposal $notice) => $notice->payload['text'])->all());
    expect($card->subject_id)->toBe($source->roomId)
        ->and($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->payload['customer_notified'])->toBeFalse()
        ->and(implode(' ', $notices))->not->toContain('Přiřazení se vrátilo');
});

it('vrácení přiřazení zastaví běžící navazující tah: řemeslník dostane předání a nový tah nevznikne', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'));
    $handoff = FollowUpTurns::handoff($company, (string) $source->roomId);
    CompanyActions::run($company, new AssignRoom($source->roomId, People::create($company, 'Jana', '+420731000111')));
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    app(EventConsumers::class)->run();

    FollowUpTurns::run(FollowUpTurns::job(), [function () use ($company, $source) {
        expect(CompanyActions::run($company, new UnassignRoom($source->roomId), actor: $this->scene->tradesman())->ok())->toBeTrue();

        return ReplyTurns::call('Řemeslník se ozve.');
    }]);
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    $follow = FollowUpTurns::turns($company)[0];
    $last = Turns::handoffs($company)[1];
    expect(Turns::handoffs($company))->toHaveCount(2)
        ->and($follow->reopened_at)->not->toBeNull()
        ->and($last['turn_id'])->toBe($follow->id)
        ->and($last['payload']['customer_notified'])->toBeFalse()
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->where('turn_id', $follow->id)->value('subject_id')))->toBe($source->roomId)
        ->and(FollowUpTurns::outbound($company, (string) $source->roomId))->not->toContain('Řemeslník se ozve.')
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1)
        ->and(FollowUpTurns::turns($company))->toHaveCount(1);
});

it('odeslaná odpověď navazujícího tahu ani starší stažená odpověď předání nezaloží', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);
    $input = FollowUpTurns::turns($company)[0]->last_input_id;
    $replies = DB::connection('pgsql_owner')->table('room_messages')->where('reply_to_id', $input);
    (clone $replies)->where('body', ReplyTurns::HANDOFF_TEXT)->update(['status' => 'withdrawn']);
    (clone $replies)->where('body', 'Řemeslník se ozve.')->update(['status' => 'sent']);

    CompanyContext::run($company->id, fn () => app(UndeliveredFollowUps::class)->replyWithdrawn($company->id, AssistantMode::Customer, $room, [$input]));

    expect(Turns::handoffs($company))->toHaveCount(1);
});

it('po tahu zůstala nová zpráva: job pošle běžný tah', function (bool $atCeiling) {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    $input = Rooms::sms($company, '+420602111222', 'A kdy?');
    if ($atCeiling) {
        app(TurnJournal::class)->start($company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');
        Rooms::sms($company, '+420602111222', 'A za kolik?');
    }
    $before = Queue::pushed(RunAssistantTurn::class)->count();

    FollowUpTurns::run(new RunFollowUpTurn($company->id, 'room', $room, AssistantMode::Customer, $handoff, $atCeiling ? RecoverAssistantTurn::ROUNDS : 0), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    expect(Queue::pushed(RunAssistantTurn::class)->count())->toBe($before + 1);
})->with(['běžné kolo' => [false], 'strop kol' => [true]]);

it('když selže i poslední kolo, zůstane critical a další job se neposílá', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    Log::spy();

    (new RunFollowUpTurn($company->id, 'room', $room, AssistantMode::Customer, $handoff, RecoverAssistantTurn::ROUNDS))->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));

    expect(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1);
    Log::shouldHaveReceived('critical')->once();
});

it('přesměrování až po odeslání jobu: job se pošle znovu pod zámkem cílové místnosti', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'));
    $handoff = FollowUpTurns::handoff($company, (string) $source->roomId);
    $target = CompanyActions::run($company, new AssignRoom($source->roomId, People::create($company, 'Jana', '+420731000111')))->data['room_id'];
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);

    FollowUpTurns::run(new RunFollowUpTurn($company->id, 'room', (string) $source->roomId, AssistantMode::Customer, $handoff), []);

    expect(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->subjectId === $target))->toHaveCount(2)
        ->and(FollowUpTurns::turns($company))->toBe([]);
});

it('job, který vypršel před založením tahu, navazující tah neztratí a zkusí další kolo', function () {
    $company = $this->scene->company;
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, FollowUpTurns::room($company)), FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();

    $job->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));

    Queue::assertNotPushed(RecoverAssistantTurn::class);
    expect(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $pushed) => $pushed->proposalId === $job->proposalId && $pushed->round === 1))->toHaveCount(1);
});

it('slova zmizela před tahem (výmaz): tah skončí bez šablony a řemeslník dostane otázku', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    app(CustomerFollowUp::class)->start($company->id, AssistantMode::Customer, 'room', $room, $handoff);
    DB::connection('pgsql_owner')->table('proposals')->where('id', $handoff)->update(['answer' => '{}']);
    $model = FakeModel::swap([]);

    Turns::run($company, $room);

    expect($model->prompts())->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse();
});
