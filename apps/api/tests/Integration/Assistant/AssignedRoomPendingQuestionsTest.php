<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

/*
 * Petr psal z neznámého čísla a Bára se kvůli němu zeptala řemeslníka. Řemeslník pak jeho místnost
 * přiřadil Janě (#477). Člověk by věděl, že se už ptal: Bára se znovu ptát nemá (#619). Otázka se
 * nepřesouvá, jen je vidět přes přesměrování, takže se po vrácení přiřazení (#692) sama vrátí k Petrovi.
 */
beforeEach(function () {
    RoomReturnScene::meet($this);
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeš starý kotel?', 'options' => ['Odvezu ho', 'Neodvezu ho']]),
        Reply::withText('Zeptám se.'),
    ]);
    Turns::run($this->company, $this->petr->roomId);
    [$this->asked] = RoomReturnScene::cards($this, 'question');
    expect($this->asked->subject_id)->toBe($this->petr->roomId);
});

/** Petrova místnost přiřazená Janě a jeho další zpráva, která už je vstupem Janina tahu. */
function assignPetrToJana(mixed $test): void
{
    RoomReturnScene::assign($test);
    RoomReturnScene::petrWrites($test);
}

/** Tah nad místností s fake modelem; `$room` je výchozí Janina. @param list<Reply> $replies */
function assignedRoomTurn(mixed $test, array $replies, ?string $room = null): FakeModel
{
    $model = FakeModel::swap($replies);
    Turns::run($test->company, $room ?? $test->jana->roomId);

    return $model;
}

/** Co model dostal zpátky po `$call`. volání nástroje v tahu. */
function assignedToolResultAfter(FakeModel $model, int $call): string
{
    return json_encode($model->prompts()[$call]->messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function assignedFirstToolResult(FakeModel $model): string
{
    return assignedToolResultAfter($model, 1);
}

/** @return list<Proposal> */
function assignedRoomQuestions(mixed $test): array
{
    return array_values(array_filter(RoomReturnScene::cards($test, 'question'), fn (Proposal $card) => $card->payload['kind'] === 'text'));
}

/**
 * Petr i Karel vedou k Janě a tah nad Petrovou zprávou nahradil Karlovu otázku.
 *
 * @return array{string, Proposal} Karlova místnost a nástupce jeho otázky
 */
function karelsQuestionReplacedOverPetrsMessage(mixed $test): array
{
    $karel = (string) Rooms::receive($test->company, new IncomingMessage('sms', 'test', 'karel', 'Dotaz Karla.', conversationKey: 'karel'))->roomId;
    assignedRoomTurn($test, [Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Přijedeš ke Karlovi?']), Reply::withText('Zeptám se.')], $karel);
    $karels = assignedRoomQuestions($test)[1];
    expect(CompanyActions::run($test->company, new AssignRoom($karel, $test->person))->ok())->toBeTrue();
    assignPetrToJana($test);
    assignedRoomTurn($test, [assignedReplacing($karels->id, 'Přijedeš ke Karlovi v pátek?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, , $written] = assignedRoomQuestions($test);
    expect($written->subject_id)->toBe($karel);

    return [$karel, $written];
}

function assignedReplacing(string $id, string $question = 'Odvezeš starý kotel Junkers?'): Reply
{
    return Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => $question, 'replaces' => $id]);
}

function assignedWaitingOn(string $id): Reply
{
    return Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $id]);
}

it('po přiřazení vidí Bára otázku, kterou už položila, a na stav se jen odkáže', function () {
    assignPetrToJana($this);

    $model = assignedRoomTurn($this, [assignedWaitingOn($this->asked->id), Reply::withText('Pořád čekám.'), ReplyTurns::forcedFails()]);

    // Možnosti otázky kontext otázek nenese; v celém promptu jsou právě jednou, ve vstupu volání v paměti nástrojů,
    // která jde za místností (#1719).
    $system = $model->prompts()[0]->system;
    expect($system)->toContain($this->asked->id, 'Odvezeš starý kotel?')
        ->and(substr_count($system, 'Odvezu ho'))->toBe(1)
        ->and(substr_count($system, ToolMemoryBlock::HEADER."\n"))->toBe(1)
        ->and(substr($system, (int) strpos($system, ToolMemoryBlock::HEADER)))->toContain(AskTradesmanTool::NAME.' {"options":["Odvezu ho"')
        ->and(assignedFirstToolResult($model))->not->toContain('už nečeká')
        ->and(assignedRoomQuestions($this))->toHaveCount(1)
        ->and(assignedRoomQuestions($this)[0]->status)->toBe(ProposalStatus::Pending);
});

it('po přiřazení vidí Bára jen otázky spojených místností, ne cizího člověka', function () {
    $other = Proposals::room($this->company, '+420777123457');
    Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Otázka z jiné místnosti'], $other));
    assignPetrToJana($this);

    $model = assignedRoomTurn($this, [Reply::withText('Dobrý den.'), ReplyTurns::forcedFails()]);

    expect($model->prompts()[0]->system)->toContain('Odvezeš starý kotel?')->not->toContain('Otázka z jiné místnosti');
});

it('doplnění nahradí otázku tam, kde leží: nástupce má subjekt předchůdce a stará je pryč', function () {
    assignPetrToJana($this);

    assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);

    [$old, $new] = assignedRoomQuestions($this);
    expect($old->id)->toBe($this->asked->id)
        ->and($old->status)->toBe(ProposalStatus::Withdrawn)
        ->and($new->status)->toBe(ProposalStatus::Pending)
        ->and($new->supersedes_id)->toBe($old->id)
        ->and($new->subject_type)->toBe($old->subject_type)
        ->and($new->subject_id)->toBe($this->petr->roomId);
});

it('otázku mezitím vyřízenou nenahradí a model se dozví, že je vyřízená', function () {
    assignPetrToJana($this);
    expect(Proposals::answer($this->company, $this->owner->id, $this->asked->id, ['text' => 'Odvezu.'])->ok())->toBeTrue();
    BlindFake::knows($this->asked->id, 'souběh: řemeslník otázku vyřídil dřív, než model poslal volání; vyřízená v promptu už není a nástroj ji má odmítnout');

    $model = assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Dobře.'), ReplyTurns::forcedFails()]);

    expect(assignedFirstToolResult($model))->toContain('Otázka už je vyřízená')
        ->and(assignedRoomQuestions($this))->toHaveCount(1);
});

it('otázku bez práva na text vidí jen jako údaj o čekání a nenahradí ji', function () {
    $internal = Proposals::id(Proposals::send($this->company, new RaiseProposal('question', RoomSubject::NAME, $this->petr->roomId, ['kind' => 'text', 'text' => 'Marže 30 %, půjde sleva?'], (string) Str::uuid7(), turnId: Turns::finished($this->company, AssistantMode::Tradesman, $this->petr->roomId), toolCallId: 'call_seed', about: About::card())));
    assignPetrToJana($this);

    $model = assignedRoomTurn($this, [assignedReplacing($internal), Reply::withText('Dobře.'), ReplyTurns::forcedFails()]);

    expect($model->prompts()[0]->system)->toContain($internal)->not->toContain('Marže')
        ->and(assignedFirstToolResult($model))->toContain('Tuhle otázku nahradit nejde')
        ->and(Proposals::load($this->company, $internal)->status)->toBe(ProposalStatus::Pending);
});

it('oznámení o návratu zákazníka se přes přiřazení nezdvojí', function () {
    Proposals::id(Proposals::raise($this->company, NoticeType::NAME, ['text' => TurnQuestion::CUSTOMER_BACK], $this->petr->roomId));
    assignPetrToJana($this);

    assignedRoomTurn($this, [assignedWaitingOn($this->asked->id), Reply::withText('Čekám.'), ReplyTurns::forcedFails()]);

    expect(RoomReturnScene::cards($this, NoticeType::NAME))->toHaveCount(1);
});

it('předání téhož tématu z přiřazené místnosti řemeslník znovu nedostane', function () {
    $waiting = Proposals::id(Proposals::send($this->company, new RaiseProposal('question', RoomSubject::NAME, $this->petr->roomId, [
        'kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(),
        'pending_tools' => [], 'customer_notified' => true, 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null,
    ], (string) Str::uuid7(), turnId: Turns::finished($this->company, AssistantMode::Customer, $this->petr->roomId), toolCallId: 'call_seed', about: About::card())));
    assignPetrToJana($this);

    assignedRoomTurn($this, [ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]])]);

    expect(Turns::handoffs($this->company))->toHaveCount(1)
        ->and(Proposals::load($this->company, $waiting)->status)->toBe(ProposalStatus::Pending)
        ->and(array_map(fn (Proposal $notice) => $notice->payload['text'], RoomReturnScene::cards($this, NoticeType::NAME)))->toBe([TurnQuestion::CUSTOMER_BACK]);
});

it('po vrácení přiřazení otázka zase patří jen Petrovi', function () {
    assignPetrToJana($this);
    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);
    BlindFake::knows($this->asked->id, 'test chyby: po vrácení přiřazení Petrova otázka do Janina promptu nepatří (test to hlídá); fake ji posílá schválně a nástroj ji má odmítnout');

    $jana = assignedRoomTurn($this, [assignedReplacing($this->asked->id), assignedWaitingOn($this->asked->id), Reply::withText('Dobře.'), ReplyTurns::forcedFails()]);
    expect($jana->prompts()[0]->system)->not->toContain($this->asked->id, 'Odvezeš starý kotel?')
        ->and(assignedFirstToolResult($jana))->toContain('Otázku nešlo položit')
        ->and(assignedToolResultAfter($jana, 2))->toContain('už nečeká')
        ->and(assignedRoomQuestions($this))->toHaveCount(1)
        ->and(assignedRoomQuestions($this)[0]->status)->toBe(ProposalStatus::Pending);

    $petr = assignedRoomTurn($this, [assignedWaitingOn($this->asked->id), Reply::withText('Čekám.')], $this->petr->roomId);
    expect($petr->prompts()[0]->system)->toContain($this->asked->id, 'Odvezeš starý kotel?')
        ->and(assignedFirstToolResult($petr))->not->toContain('už nečeká');
});

it('nástupce z tahu nad vrácenou zprávou zmizí a vrátí se původní otázka, řemeslník ví proč', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id, 'Odvezeš kotel, co Petr dopsal?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $written] = assignedRoomQuestions($this);
    expect($written->subject_id)->toBe($this->petr->roomId);

    RoomReturnScene::undo($this);
    $jobs = RoomReturnScene::turnJobs($this);

    [, , $restored] = assignedRoomQuestions($this);
    [$notice] = RoomReturnScene::cards($this, NoticeType::NAME);
    expect($jobs)->toContain($this->petr->roomId)
        ->and(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($restored->status)->toBe(ProposalStatus::Pending)
        ->and($restored->payload)->toBe($this->asked->payload)
        ->and($restored->subject_id)->toBe($this->petr->roomId)
        ->and($restored->created_at?->equalTo($this->asked->created_at))->toBeTrue()
        ->and($restored->supersedes_id)->toBeNull()
        ->and(RoomReturnScene::cards($this, NoticeType::NAME))->toHaveCount(1)
        ->and($notice->subject_id)->toBe($this->jana->roomId)
        ->and($notice->payload['text'])->toContain('Vrátila jsem původní otázku')->not->toContain('Přiřazení se vrátilo')->not->toContain('zavřela')
        ->and(RoomReturnScene::reopenedTurns($this))->not->toBeEmpty()
        ->and(Proposals::answer($this->company, $this->owner->id, $written->id, ['text' => 'Pozdě.'])->rejectionCode('none'))->toBe('already_decided');

    $model = assignedRoomTurn($this, [assignedWaitingOn($restored->id), Reply::withText('Čekám.')], $this->petr->roomId);
    expect($model->prompts()[0]->system)->toContain($restored->id, 'Odvezeš starý kotel?')->not->toContain($written->id, 'co Petr dopsal')
        ->and(assignedFirstToolResult($model))->not->toContain('už nečeká');
});

it('obnovená otázka jde zodpovědět a opakované zpracování vrácení ji nezdvojí', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);
    RoomReturnScene::replay($this);

    expect(assignedRoomQuestions($this))->toHaveCount(3)
        ->and(RoomReturnScene::cards($this, NoticeType::NAME))->toHaveCount(1);
    $restored = assignedRoomQuestions($this)[2];
    expect(Proposals::answer($this->company, $this->owner->id, $restored->id, ['text' => 'Odvezu.'])->ok())->toBeTrue();
});

it('nástupce ve vedlejší přiřazené místnosti z tahu nad vrácenou zprávou se zavře a Karlova otázka se vrátí', function () {
    [$karel, $written] = karelsQuestionReplacedOverPetrsMessage($this);
    [, $karels] = assignedRoomQuestions($this);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    $restored = assignedRoomQuestions($this)[3];
    expect(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Proposals::load($this->company, $this->asked->id)->status)->toBe(ProposalStatus::Pending)
        ->and($restored->status)->toBe(ProposalStatus::Pending)
        ->and($restored->subject_id)->toBe($karel)
        ->and($restored->payload['text'])->toBe($karels->payload['text']);
});

it('nástupce u Karla se zavře a Karlova otázka se vrátí, i když se Karel vrátil dřív než Petr', function () {
    [$karel, $written] = karelsQuestionReplacedOverPetrsMessage($this);

    expect(CompanyActions::run($this->company, new UnassignRoom($karel), (string) Str::uuid7(), Actor::tradesman($this->company->id, $this->owner->id))->ok())->toBeTrue();
    RoomReturnScene::turnJobs($this);
    expect(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Pending);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    expect(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(assignedRoomQuestions($this)[3]->subject_id)->toBe($karel)
        ->and(assignedRoomQuestions($this)[3]->status)->toBe(ProposalStatus::Pending);
});

it('nástupce, na který řemeslník stihl odpovědět, zůstane a nic se neobnoví', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $written] = assignedRoomQuestions($this);
    expect(Proposals::answer($this->company, $this->owner->id, $written->id, ['text' => 'Odvezu.'])->ok())->toBeTrue();

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    expect(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Answered)
        ->and(assignedRoomQuestions($this))->toHaveCount(2);
});

it('otázku, která vznikla taky nad vrácenou zprávou, Bára neobnoví: zavře se spolu s nástupcem', function () {
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);
    assignedRoomTurn($this, [Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeš kotel, co Petr dopsal?']), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    [, $fromReturned] = assignedRoomQuestions($this);
    Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'later2', 'Petr píše ještě jednou.', conversationKey: 'petr'));
    app(EventConsumers::class)->run();
    assignedRoomTurn($this, [assignedReplacing($fromReturned->id, 'Odvezeš kotel i s bojlerem?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, , $successor] = assignedRoomQuestions($this);
    expect($successor->supersedes_id)->toBe($fromReturned->id);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    expect(Proposals::load($this->company, $successor->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(assignedRoomQuestions($this))->toHaveCount(3)
        ->and(Proposals::load($this->company, $this->asked->id)->status)->toBe(ProposalStatus::Pending)
        ->and(RoomReturnScene::cards($this, NoticeType::NAME)[0]->payload['text'])->toContain('zavřela');
});

it('řetěz přes víc článků: zavře se poslední nástupce a obnoví se nejbližší otázka, která nevznikla nad vrácenou zprávou', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id, 'Odvezeš kotel, co Petr dopsal?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $second] = assignedRoomQuestions($this);
    Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'later2', 'Petr píše ještě jednou.', conversationKey: 'petr'));
    app(EventConsumers::class)->run();
    assignedRoomTurn($this, [assignedReplacing($second->id, 'Odvezeš kotel i s bojlerem?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, , $third] = assignedRoomQuestions($this);
    expect($third->supersedes_id)->toBe($second->id);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    $questions = assignedRoomQuestions($this);
    expect($questions)->toHaveCount(4)
        ->and(Proposals::load($this->company, $second->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Proposals::load($this->company, $third->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($questions[3]->status)->toBe(ProposalStatus::Pending)
        ->and($questions[3]->payload)->toBe($this->asked->payload)
        ->and($questions[3]->supersedes_id)->toBeNull();
});

/*
 * Defenzivní větev: původní otázka ve stavu, ze kterého nejde obnovit. V provozu nenastane, protože nahrazení ji
 * stahuje atomicky; test hlídá, že odmítnutá obnova nic nezaloží a nic nespadne.
 */
it('obnova, která se nepovede, nic nezaloží a věta řekne, že se karta zavřela', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $written] = assignedRoomQuestions($this);
    // Původní otázka mezitím není ve stavu, ze kterého jde obnovit (stažená nahrazením): akce obnovu odmítne.
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $this->asked->id)->update(['status' => ProposalStatus::Pending->value]);
    Log::spy();

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'obnovit nahrazenou otázku'))->once();
    expect(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(assignedRoomQuestions($this))->toHaveCount(2)
        ->and(RoomReturnScene::cards($this, NoticeType::NAME)[0]->payload['text'])->toContain('zavřela')->not->toContain('Vrátila');
});

it('obnovená otázka už připomenutou otázku nepřipomíná podruhé', function () {
    $this->travel(2)->hours();
    $this->travel(1)->seconds();
    Proposals::followUp();
    $reminded = Proposals::load($this->company, $this->asked->id);
    expect($reminded->reminded_at)->not->toBeNull();
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    $restored = assignedRoomQuestions($this)[2];
    expect($restored->reminded_at?->equalTo($reminded->reminded_at))->toBeTrue()->and($restored->follow_up_at)->toBeNull();
    $this->travel(3)->hours();
    Proposals::followUp();
    expect(Proposals::load($this->company, $restored->id)->reminded_at?->equalTo($reminded->reminded_at))->toBeTrue();
});

it('v řetězu obnovená otázka převezme připomínku z posledního článku', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id, 'Odvezeš kotel, co Petr dopsal?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $second] = assignedRoomQuestions($this);
    Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'later2', 'Petr píše ještě jednou.', conversationKey: 'petr'));
    app(EventConsumers::class)->run();
    assignedRoomTurn($this, [assignedReplacing($second->id, 'Odvezeš kotel i s bojlerem?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    $this->travel(2)->hours();
    $this->travel(1)->seconds();
    Proposals::followUp();
    [, , $third] = assignedRoomQuestions($this);
    $reminded = Proposals::load($this->company, $third->id);
    expect($reminded->reminded_at)->not->toBeNull();

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    $restored = assignedRoomQuestions($this)[3];
    expect($restored->reminded_at?->equalTo($reminded->reminded_at))->toBeTrue()->and($restored->follow_up_at)->toBeNull();
});

it('obnovená otázka, která ještě připomenutá nebyla, dostane původní lhůtu připomínky', function () {
    assignPetrToJana($this);
    $this->travel(1)->hours();
    assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    $restored = assignedRoomQuestions($this)[2];
    expect($restored->reminded_at)->toBeNull()
        ->and($restored->follow_up_at)->not->toBeNull()
        ->and($restored->follow_up_at?->equalTo($this->asked->follow_up_at))->toBeTrue();
});

it('otázka z doby před přiřazením po vrácení zůstane, i když tah vzal vrácenou zprávu', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedWaitingOn($this->asked->id), Reply::withText('Čekám.'), ReplyTurns::forcedFails()]);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    $kept = Proposals::load($this->company, $this->asked->id);
    expect($kept->status)->toBe(ProposalStatus::Pending)->and($kept->subject_id)->toBe($this->petr->roomId);
});

it('nástupce z tahu jen nad Janinými zprávami po vrácení zůstane, ale jeho text do Petrova tahu nejde', function () {
    RoomReturnScene::assign($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id, 'Odvezeš kotel, co Jana říkala?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $written] = assignedRoomQuestions($this);
    RoomReturnScene::petrWrites($this);

    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    expect(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $written->id)->subject_id)->toBe($this->petr->roomId)
        ->and(RoomReturnScene::cards($this, NoticeType::NAME))->toBe([]);

    $model = assignedRoomTurn($this, [assignedReplacing($written->id), Reply::withText('Dobře.')], $this->petr->roomId);

    expect($model->prompts()[0]->system)->toContain($written->id)->not->toContain('co Jana říkala')
        ->and(assignedFirstToolResult($model))->toContain('Tuhle otázku nahradit nejde')
        ->and(Proposals::load($this->company, $written->id)->status)->toBe(ProposalStatus::Pending);
});

it('pojistka #226: nástupce z Janina tahu nese klíč Petrovy místnosti, Petr ho po vrácení nezopakuje', function () {
    RoomReturnScene::assign($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id, 'Odvezeš kotel, co Jana říkala?'), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $written] = assignedRoomQuestions($this);
    RoomReturnScene::petrWrites($this);
    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);

    $petr = assignedRoomTurn($this, [Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeš kotel, co Jana říkala?']), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()], $this->petr->roomId);

    expect(assignedFirstToolResult($petr))->toContain(sprintf(TurnQuestion::ALREADY_PENDING, $written->id))
        ->and(assignedRoomQuestions($this))->toHaveCount(2);
});

it('pojistka #226: obnovená otázka si nese klíč, Petr ji po vrácení nezopakuje', function () {
    assignPetrToJana($this);
    assignedRoomTurn($this, [assignedReplacing($this->asked->id), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    RoomReturnScene::undo($this);
    RoomReturnScene::turnJobs($this);
    $restored = assignedRoomQuestions($this)[2];

    $petr = assignedRoomTurn($this, [Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeš starý kotel?']), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()], $this->petr->roomId);

    expect(assignedFirstToolResult($petr))->toContain(sprintf(TurnQuestion::ALREADY_PENDING, $restored->id))
        ->and(assignedRoomQuestions($this))->toHaveCount(3);
});

it('otázku cizí firmy tah nad přiřazenou místností nevidí ani se na ni nenaváže', function () {
    $foreign = Companies::create('Jiná firma');
    $theirs = Proposals::id(Proposals::raise($foreign, 'question', ['kind' => 'text', 'text' => 'Otázka z jiné firmy'], Proposals::room($foreign)));
    BlindFake::knows($theirs, 'test chyby: otázka cizí firmy, kterou model nemá odkud znát; fake ji posílá schválně a nástroj ji má odmítnout');
    assignPetrToJana($this);

    $model = assignedRoomTurn($this, [assignedReplacing($theirs), assignedWaitingOn($theirs), Reply::withText('Dobře.'), ReplyTurns::forcedFails()]);

    expect($model->prompts()[0]->system)->not->toContain($theirs, 'Otázka z jiné firmy')
        ->and(assignedFirstToolResult($model))->toContain('Otázku nešlo položit')
        ->and(assignedToolResultAfter($model, 2))->toContain('už nečeká')
        ->and(Proposals::load($foreign, $theirs)->status)->toBe(ProposalStatus::Pending)
        ->and(assignedRoomQuestions($this))->toHaveCount(1);
});
