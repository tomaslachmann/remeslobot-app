<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomUnassignmentSettlement;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\Actions\WithdrawTurnReplies;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Tabulka chování po vrácení přiřazení (rozhodnutí zakladatele 8. 11. 2026, #692):
 *  1. Tah běží ve chvíli vrácení a vzal zprávy obou lidí: Jana dostane novou odpověď jen ze svých zpráv.
 *  2. Karty z vrácených zpráv se zavřou, v rozhovoru po nich zůstane věta.
 *  3. Vrácené nezodpovězené zprávy bez zastavené odpovědi: Petrovi odpoví tah nad jeho místností.
 *  4. „Poslat znovu?“ se zavře, znovu poslat nejde a řemeslník ví, že zpráva možná odešla.
 * Petr je člověk z původní místnosti, Jana ta, ke které se zpráva omylem přiřadila.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    app(EventConsumers::class)->run();
    [$this->company] = Companies::two();
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $person = People::create($this->company, 'Jana', '+420731000111');
    $this->jana = Rooms::sms($this->company, '+420731000111', 'Zpráva Jany.');
    $this->petr = Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'first', 'První dotaz Petra.', conversationKey: 'petr'));
    expect(CompanyActions::run($this->company, new AssignRoom($this->petr->roomId, $person))->ok())->toBeTrue();
    $this->later = Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'later', 'Petr píše dál.', conversationKey: 'petr'));
    expect($this->later->roomId)->toBe($this->jana->roomId);
    app(EventConsumers::class)->run();
});

function undoAssignment(mixed $test): void
{
    expect(CompanyActions::run($test->company, new UnassignRoom($test->petr->roomId), (string) Str::uuid7(), Actor::tradesman($test->company->id, $test->owner->id))->ok())->toBeTrue();
}

/** @return list<string> místnosti, nad kterými po událostech čeká nový tah Báry */
function turnJobs(mixed $test): array
{
    Queue::fake();
    app(EventConsumers::class)->run();

    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Customer && $job->companyId === $test->company->id)
        ->map(fn (RunAssistantTurn $job) => $job->subjectId)->values()->all();
}

/** @return list<Proposal> */
function roomCards(mixed $test, string $type): array
{
    return CompanyContext::run($test->company->id, fn () => array_values(Proposal::query()->where('type', $type)->orderBy('id')->get()->all()));
}

/** Zpráva Báry v Janině místnosti ve stavu „možná došla“, jako po výpadku poskytovatele. */
function outboundUnknown(mixed $test, string $replyTo): RoomMessage
{
    $id = (string) Str::uuid7();
    People::run($test->company, new InsertRow('room_messages', [
        'id' => $id, 'company_id' => $test->company->id, 'room_id' => $test->jana->roomId,
        'direction' => 'outbound', 'author_kind' => 'assistant', 'channel' => 'sms',
        'body' => 'Odpověď, u které se neví, jestli došla.', 'status' => 'unknown', 'initiated_by' => 'reply',
        'reply_to_id' => $replyTo, 'dispatch_after' => now()->subMinute(), 'local_date' => '2026-11-05', 'send_window' => 'company',
        'dispatched_room_id' => $test->jana->roomId,
    ]));

    return Rooms::message($test->company, $id);
}

/** @return list<RoomMessage> odchozí zprávy Janiny místnosti od nejstarší */
function roomOutbound(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => array_values(RoomMessage::query()->where('room_id', $test->jana->roomId)->where('direction', 'outbound')->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** První odpověď Báry v Janině místnosti. */
function queuedReply(mixed $test): RoomMessage
{
    return roomOutbound($test)[0];
}

function replayUnassignment(mixed $test): void
{
    CompanyContext::run($test->company->id, function () {
        $row = DB::table('domain_events')->where('type', 'room.unassigned')->orderByDesc('seq')->first();
        app(RoomUnassignmentSettlement::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
}

it('případ 1: tah zastavený vrácením nic nepředá, Jana dostane novou odpověď jen ze svých zpráv a Petr ze svých', function () {
    $model = FakeModel::swap([
        function () {
            undoAssignment($this);

            return ReplyTurns::call('Odpověď nad oběma lidmi.');
        },
        ReplyTurns::call('Odpověď jen Janě.'),
        ReplyTurns::checkPasses(),
        ReplyTurns::call('Odpověď Petrovi.'),
    ]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeTrue()
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);
    expect(turnJobs($this))->toBe([$this->petr->roomId]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeFalse()
        ->and(Turns::run($this->company, $this->jana->roomId))->toBeFalse();
    $forJana = roomOutbound($this);
    expect($forJana)->toHaveCount(1)
        ->and($forJana[0]->body)->toContain('Odpověď jen Janě.')
        ->and($forJana[0]->reply_to_id)->toBe($this->jana->messageId)
        ->and(Turns::inputsOf($model->prompts()[1]))->toContain('Zpráva Jany.')->not->toContain('Petr píše dál.')
        ->and(Turns::run($this->company, $this->petr->roomId))->toBeFalse();
    $prompts = $model->prompts();
    expect(Turns::inputsOf($prompts[array_key_last($prompts)]))->toContain('Petr píše dál.')->not->toContain('Zpráva Jany.')
        ->and(Turns::all($this->company))->toHaveCount(3);
});

it('případ 1: když je poslední vstup Janin, tah nad oběma po vrácení taky mlčí', function () {
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    $model = FakeModel::swap([
        function () {
            undoAssignment($this);

            return ReplyTurns::call('Odpověď nad oběma lidmi.');
        },
        ReplyTurns::call('Odpověď jen Janě.'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->company, $this->jana->roomId);

    expect(Turns::outbound($this->company, $this->jana->roomId))->toBe([]);
    Turns::run($this->company, $this->jana->roomId);
    $forJana = Turns::outbound($this->company, $this->jana->roomId);
    expect($forJana)->toHaveCount(1)
        ->and(Turns::inputsOf($model->prompts()[1]))->toContain('Jana dodává.')->not->toContain('Petr píše dál.');
});

it('případ 1: vrácení během kontroly odpovědi: šablona ani předání nevzniknou a Jana dostane nový tah', function () {
    FakeModel::swap([
        ReplyTurns::call('Odpověď nad oběma lidmi.'),
        function () {
            undoAssignment($this);

            return ReplyTurns::checkPasses();
        },
        ReplyTurns::call('Odpověď jen Janě.'),
        ReplyTurns::checkPasses(),
    ]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeTrue()
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);
    Turns::run($this->company, $this->jana->roomId);
    expect(Turns::outbound($this->company, $this->jana->roomId))->toHaveCount(1);
});

it('případ 1: zařazená odpověď na Janin vstup, kterou tah psal i nad Petrem, se stáhne a Jana dostane novou', function () {
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses(), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses(), ReplyTurns::call('Odpověď Petrovi.')]);
    Turns::run($this->company, $this->jana->roomId);
    $mixed = queuedReply($this);
    expect($mixed->status)->toBe(OutboundStatus::Queued);

    undoAssignment($this);

    expect(array_values(array_unique(turnJobs($this))))->toEqualCanonicalizing([$this->jana->roomId, $this->petr->roomId])
        ->and(Rooms::message($this->company, $mixed->id)->status)->toBe(OutboundStatus::Withdrawn);
    Turns::run($this->company, $this->jana->roomId);
    $forJana = array_values(array_filter(roomOutbound($this), fn (RoomMessage $message) => $message->status === OutboundStatus::Queued));
    expect($forJana)->toHaveCount(1)->and($forJana[0]->body)->toContain('Odpověď jen Janě.');
});

it('případ 1: odpověď, která už Janě odešla, se neopakuje', function () {
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses()]);
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    Turns::run($this->company, $this->jana->roomId);
    $reply = queuedReply($this);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $reply->id)->update(['status' => 'sent', 'dispatched_room_id' => $this->jana->roomId]);

    undoAssignment($this);

    expect(turnJobs($this))->not->toContain($this->jana->roomId)
        ->and(Rooms::message($this->company, $reply->id)->status)->toBe(OutboundStatus::Sent);
});

it('případ 1: opakované zpracování po pádu konzumenta nic nezdvojí', function () {
    FakeModel::swap([Reply::withText('Nevím.'), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    app(EventConsumers::class)->run();
    undoAssignment($this);
    app(EventConsumers::class)->run();
    [$turn] = Turns::all($this->company);
    $notices = roomCards($this, 'notice');

    replayUnassignment($this);
    replayUnassignment($this);

    expect(roomCards($this, 'notice'))->toHaveCount(count($notices))
        ->and(Turns::all($this->company)[0]->reopened_at)->toEqual($turn->reopened_at);
    Turns::run($this->company, $this->jana->roomId);
    Turns::run($this->company, $this->jana->roomId);
    expect(Turns::all($this->company))->toHaveCount(2);
});

it('případ 2: karta z vrácené zprávy zmizí, řemeslník v rozhovoru vidí proč a Jana se o ní nedozví', function () {
    $model = FakeModel::swap([Reply::withText('Nevím, předám to.'), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    app(EventConsumers::class)->run();
    [$card] = roomCards($this, 'question');

    undoAssignment($this);
    app(EventConsumers::class)->run();

    $reloaded = Proposals::load($this->company, $card->id);
    [$notice] = roomCards($this, 'notice');
    expect($reloaded->status)->toBe(ProposalStatus::Withdrawn)
        ->and($notice->subject_id)->toBe($this->jana->roomId)
        ->and($notice->payload['text'])->toContain('Vrácením přiřazení')->not->toContain('karta')->not->toContain('Petr')->not->toContain('Jana')
        ->and(Proposals::answer($this->company, $this->owner->id, $card->id, ['text' => 'Pozdě.'])->rejectionCode('none'))->toBe('already_decided');
    Turns::run($this->company, $this->jana->roomId);
    $prompts = $model->prompts();
    expect(json_encode($prompts[array_key_last($prompts)]))->not->toContain($card->id);
});

it('případ 2: karta, na kterou řemeslník stihl odpovědět dřív, zůstane rozhodnutá a věta nevznikne', function () {
    FakeModel::swap([Reply::withText('Nevím, předám to.')]);
    Turns::run($this->company, $this->jana->roomId);
    app(EventConsumers::class)->run();
    [$card] = roomCards($this, 'question');
    expect(Proposals::answer($this->company, $this->owner->id, $card->id, ['text' => 'Vyřídím sám.'])->ok())->toBeTrue();

    undoAssignment($this);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Answered)
        ->and(roomCards($this, 'notice'))->toBe([]);
});

it('případ 3: vrácené nezodpovězené zprávy bez zastavené odpovědi dostane Petr jediným tahem', function () {
    $model = FakeModel::swap([ReplyTurns::call('Odpověď Petrovi.')]);

    undoAssignment($this);

    expect(turnJobs($this))->toBe([$this->petr->roomId]);
    Turns::run($this->company, $this->petr->roomId);
    expect(Turns::all($this->company))->toHaveCount(1)
        ->and(Turns::run($this->company, $this->petr->roomId))->toBeFalse()
        ->and(Turns::outbound($this->company, $this->petr->roomId))->toHaveCount(1)
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([])
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('Petr píše dál.')->not->toContain('Zpráva Jany.');
});

it('případ 4: „Poslat znovu?“ se zavře s větou, že zpráva možná odešla, a znovu poslat nejde', function () {
    $message = outboundUnknown($this, $this->later->messageId);
    $ask = fn (int $attempt) => CompanyContext::run($this->company->id, fn () => app(ResendQuestion::class)->ask($message->refresh(), $attempt, null, null));
    expect($ask(1)->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    [$card] = array_values(array_filter(roomCards($this, 'approval'), fn (Proposal $proposal) => $proposal->status === ProposalStatus::Pending));

    undoAssignment($this);
    app(EventConsumers::class)->run();

    [$notice] = roomCards($this, 'notice');
    expect(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($notice->payload['text'])->toContain('Možná odešla')->not->toContain('software')
        ->and(Rooms::message($this->company, $message->id)->status)->toBe(OutboundStatus::Unknown)
        ->and(Proposals::answer($this->company, $this->owner->id, $card->id, ['decision' => 'approve'])->rejectionCode('none'))->toBe('already_decided');

    // Pozdější otázka k téže zprávě (převzetí po vrácení) „Poslat znovu?“ znovu nenabídne.
    expect($ask(2)->ok())->toBeFalse();
});

it('případ 4: souhlas stihnutý těsně před vrácením zprávu k Janě znovu nepošle', function () {
    $message = outboundUnknown($this, $this->later->messageId);
    expect(CompanyContext::run($this->company->id, fn () => app(ResendQuestion::class)->ask($message, 1, null, null))->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    [$card] = array_values(array_filter(roomCards($this, 'approval'), fn (Proposal $proposal) => $proposal->status === ProposalStatus::Pending));
    expect(Proposals::answer($this->company, $this->owner->id, $card->id, ['decision' => 'approve'])->ok())->toBeTrue();

    undoAssignment($this);
    app(EventConsumers::class)->run();

    expect(Rooms::message($this->company, $message->id)->status)->toBe(OutboundStatus::Unknown)
        ->and(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Answered);
});

it('stahování odpovědí tahu sahá jen do vlastní firmy', function () {
    $foreign = Companies::create('Cizí firma');
    $foreignRoom = Rooms::sms($foreign, '+420731000222', 'Cizí zpráva.')->roomId;

    expect(fn () => CompanyActions::run($this->company, new WithdrawTurnReplies($foreignRoom, (string) Str::uuid7())))
        ->toThrow(ModelNotFoundException::class);
});

it('událost vrácení nese jen odkazy, žádné osobní údaje', function () {
    undoAssignment($this);

    expect(CompanyActions::events($this->company, 'room.unassigned'))->toContainNoPersonalData(['Petr', 'Jana', '+420731000111', 'Zpráva Jany.']);
});
