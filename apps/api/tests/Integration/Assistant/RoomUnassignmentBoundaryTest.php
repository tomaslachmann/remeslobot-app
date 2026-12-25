<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnCursor;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Domain\Rooms\RoomMessage;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Kam vrácení přiřazení nesmí dosáhnout (#692): tahy, kterých se netýká, odpověď, která už možná
 * odešla, a další vrácení v téže místnosti. Scéna je v {@see RoomReturnScene}; přiřazení a Petrovu
 * další zprávu si každý test přidá tam, kde je v jeho příběhu potřebuje.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
    GrantedAreas::install(false);
    RoomReturnScene::meet($this);
});

/** Odpověď s cenou: bez povolení čeká na kartě schválení a zákazník mezitím dostane šablonu. */
function replyForApproval(mixed $test): Reply
{
    return ReplyTurns::call('Pokládka vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($test->company), 'quantity' => 12]]);
}

/** První tah vyřídí Janu i Petra a odpověď odejde, druhý má Petra už jen v historii a založí kartu. */
function cardFromTurnWithPetrInHistory(mixed $test): object
{
    RoomReturnScene::assign($test);
    RoomReturnScene::petrWrites($test);
    FakeModel::swap([ReplyTurns::call('První odpověď.'), ReplyTurns::checkPasses(), replyForApproval($test), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->jana->roomId);
    RoomReturnScene::markOutbound($test, RoomReturnScene::outbound($test)[0]);
    Rooms::sms($test->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    Turns::run($test->company, $test->jana->roomId);

    return RoomReturnScene::cards($test, 'approval')[0];
}

/** Odpověď Janě ve frontě a tah po pádu workeru pořád běží. */
function turnCrashedAfterReply(mixed $test): void
{
    RoomReturnScene::assign($test);
    RoomReturnScene::petrWrites($test);
    Rooms::sms($test->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses()]);
    RoomReturnScene::crashAfterReply($test);
}

function lateReply(mixed $test, string $turnId): QueueMessage
{
    return new QueueMessage($test->jana->roomId, 'sms', $test->jana->messageId, 'Další odpověď.', InitiatedBy::Reply, true, TurnKey::call($turnId, 9, 0), 'company');
}

it('S1: starší tah jen nad Janinými vstupy: karta zůstane a tah se neotevře', function () {
    RoomReturnScene::assign($this);
    FakeModel::swap([replyForApproval($this), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    [$card] = RoomReturnScene::cards($this, 'approval');
    RoomReturnScene::markOutbound($this, RoomReturnScene::outbound($this)[0]);
    RoomReturnScene::petrWrites($this);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Pending)
        ->and(RoomReturnScene::reopenedTurns($this))->toBe([]);
});

it('S1: novější tah, který má Petra jen v historii: karta zůstane a tah se neotevře', function () {
    $card = cardFromTurnWithPetrInHistory($this);
    RoomReturnScene::markOutbound($this, RoomReturnScene::outbound($this)[1]);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Pending)
        ->and(RoomReturnScene::reopenedTurns($this))->toBe([]);
});

it('S1: tah se zařazenou šablonou, který vrácené zprávy nevzal: karta zůstane, Janě se odpoví znovu', function () {
    $card = cardFromTurnWithPetrInHistory($this);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Pending)
        ->and(RoomReturnScene::reopenedTurns($this))->toHaveCount(1);
});

it('S2: Janina odpověď z tahu založeného před přiřazením se po vrácení nestáhne a druhá nepřijde', function () {
    FakeModel::swap([ReplyTurns::call('Odpověď Janě.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    [$queued] = RoomReturnScene::outbound($this);
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);

    RoomReturnScene::undo($this);

    expect(RoomReturnScene::turnJobs($this))->not->toContain($this->jana->roomId)
        ->and(Rooms::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Queued)
        ->and(RoomReturnScene::reopenedTurns($this))->toBe([])
        ->and(RoomReturnScene::outbound($this))->toHaveCount(1);
});

it('S3: odpověď, která možná odešla, Jana podruhé nedostane', function (OutboundStatus $status) {
    turnCrashedAfterReply($this);
    RoomReturnScene::markOutbound($this, RoomReturnScene::outbound($this)[0], $status);

    RoomReturnScene::undo($this);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeFalse()
        ->and(RoomReturnScene::turnJobs($this))->not->toContain($this->jana->roomId)
        ->and(RoomReturnScene::outbound($this))->toHaveCount(1);
})->with(['předává se' => OutboundStatus::Dispatching, 'neví se' => OutboundStatus::Unknown]);

it('S4: tah, který běží dál i po převzetí vrácení konzumentem, další odpověď neodešle', function () {
    turnCrashedAfterReply($this);
    RoomReturnScene::markOutbound($this, RoomReturnScene::outbound($this)[0]);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    expect(CompanyActions::run($this->company, lateReply($this, Turns::all($this->company)[0]->id))->rejectionCode('none'))->toBe(RefuseOutbound::ASSIGNMENT_RETURNED);
});

it('S4: druhé vrácení v téže místnosti zastaví tah i po převzetí toho prvního', function () {
    RoomReturnScene::assign($this);
    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();
    RoomReturnScene::assign($this);
    FakeModel::swap([function () {
        RoomReturnScene::undo($this);

        return ReplyTurns::call('Odpověď nad oběma lidmi.');
    }]);

    Turns::run($this->company, $this->jana->roomId);

    expect(RoomReturnScene::outbound($this))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);
});

it('S5: vrácení se netýká tahu nad jinou místností, jeho zprávu zařazení neodmítne', function () {
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);
    $other = Rooms::sms($this->company, '+420731000222', 'Dotaz někoho dalšího.');
    app(EventConsumers::class)->run();
    FakeModel::swap([ReplyTurns::call('Odpověď někomu dalšímu.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $other->roomId);

    RoomReturnScene::undo($this);

    expect(CompanyActions::run($this->company, lateReply($this, Turns::all($this->company)[0]->id))->ok())->toBeTrue();
});

it('S6: karta ke schválení z tahu, který přestal platit, se stáhne a šablona „ozvu se“ neodejde', function () {
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    FakeModel::swap([replyForApproval($this), function () {
        RoomReturnScene::undo($this);

        return ReplyTurns::checkPasses();
    }]);

    Turns::run($this->company, $this->jana->roomId);

    [$card] = RoomReturnScene::cards($this, 'approval');
    expect($card->status)->toBe(ProposalStatus::Withdrawn)
        ->and(RoomReturnScene::outbound($this))->toBe([]);
});

it('S7: připomínka bez vstupu, o které se neví, jestli došla, jde po souhlasu poslat znovu', function () {
    $reminder = (new RoomMessage)->forceFill(['status' => OutboundStatus::Unknown, 'reply_to_id' => null]);

    expect(RequeueMessage::resendable($reminder, null))->toBeTrue();
});

it('L2: tah, který znovu otevřelo něco jiného než vrácení, taky nic nepředá', function () {
    RoomReturnScene::assign($this);
    FakeModel::swap([function () {
        app(TurnCursor::class)->reopen($this->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $this->jana->roomId, [$this->jana->messageId]);

        return ReplyTurns::call('Odpověď, která už neplatí.');
    }]);

    Turns::run($this->company, $this->jana->roomId);

    expect(RoomReturnScene::outbound($this))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);
});

it('L3: znovu otevřený rozpracovaný tah skončí, aniž by se Bára pustila do přemýšlení', function () {
    $journal = app(TurnJournal::class);
    $turn = $journal->start($this->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $this->jana->roomId, null, $this->jana->messageId, 'test');
    $journal->reopenTurn($turn);
    $model = FakeModel::swap([]);

    Turns::run($this->company, $this->jana->roomId);

    expect($model->prompts())->toBe([])
        ->and(Turns::all($this->company)[0]->state)->toBe('done');
});

it('L4: tah, kterého se vrácení dotklo jen vzatým vstupem a nic z něj nezbylo, se neotevře', function () {
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    RoomReturnScene::markOutbound($this, RoomReturnScene::outbound($this)[0], OutboundStatus::Failed);

    RoomReturnScene::undo($this);

    expect(RoomReturnScene::turnJobs($this))->not->toContain($this->jana->roomId)
        ->and(RoomReturnScene::reopenedTurns($this))->toBe([]);
});

it('L5: odpověď na vrácený vstup zastaví samo vrácení a Janě pak odpoví nový tah', function () {
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses(), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);

    RoomReturnScene::undo($this);

    expect(RoomReturnScene::turnJobs($this))->toContain($this->jana->roomId);
    Turns::run($this->company, $this->jana->roomId);
    expect(collect(RoomReturnScene::outbound($this))->last()?->body)->toContain('Odpověď jen Janě.');
});

it('L8: jen u nejistého odeslání věta řekne, že zpráva možná odešla', function () {
    $persona = new AssistantPersona('Bára', AssistantGender::Female, TradesmanAddress::Informal);
    $question = app(ResendQuestion::class);
    $withdrawn = (new RoomMessage)->forceFill(['status' => OutboundStatus::Withdrawn]);
    $unknown = (new RoomMessage)->forceFill(['status' => OutboundStatus::Unknown]);

    expect($question->closingNote($withdrawn)->sentence($persona, 1))->toContain('zavřela jsem to')->not->toContain('Možná odešla')
        ->and($question->closingNote($unknown)->sentence($persona, 1))->toContain('Možná odešla');
});
