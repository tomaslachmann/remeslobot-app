<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ReturnDuringSend;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Krátká okna kolem vrácení přiřazení (#692): odpověď, kterou vrácení předběhne až při zařazení,
 * a tah založený těsně po zápisu času vrácení. Scéna je v {@see RoomReturnScene}.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
    GrantedAreas::install(false);
    RoomReturnScene::build($this);
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
});

/** Janě po vrácení odpoví nový tah a dostane jednu odpověď. */
function janaGetsNewReply(mixed $test): void
{
    expect(RoomReturnScene::turnJobs($test))->toContain($test->jana->roomId);
    Turns::run($test->company, $test->jana->roomId);
    $forJana = Turns::outbound($test->company, $test->jana->roomId);
    expect($forJana)->toHaveCount(1)->and($forJana[0]['body'])->toContain('Odpověď jen Janě.');
}

/** První odpověď modelu, před kterou se založení tahu přesune na `$moment`. */
function firstReplyFromTurnAt(mixed $test, string $moment): Closure
{
    return function () use ($test, $moment) {
        RoomReturnScene::moveTurn($test, $moment);

        return ReplyTurns::call('Odpověď nad oběma lidmi.');
    };
}

it('L2: vrácení těsně před zařazením: odpověď se odmítne, tah skončí bez pádu i předání a Jana dostane nový', function () {
    app()->instance(OutboundMessages::class, $send = new ReturnDuringSend($this));
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses(), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses()]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeFalse()
        ->and($send->result?->ok())->toBeFalse()
        ->and($send->result?->data['code'] ?? null)->toBe(RefuseOutbound::ASSIGNMENT_RETURNED)
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);

    app()->bind(OutboundMessages::class, OutboundQueue::class);
    janaGetsNewReply($this);
});

it('L2: odmítnutá odpověď stáhne i zprávu řemeslníkovi „rovnou odpověděla“', function () {
    $item = PriceList::confirmedItem($this->company);
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    app()->instance(OutboundMessages::class, new ReturnDuringSend($this));
    FakeModel::swap([ReplyTurns::call('Pokládka vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]), ReplyTurns::checkPasses()]);

    Turns::run($this->company, $this->jana->roomId);

    [$notice] = RoomReturnScene::cards($this, 'notice');
    expect($notice->status)->toBe(ProposalStatus::Withdrawn);
});

it('L2 a L3: tah založený hned po zápisu času vrácení se zastaví a otevře ho konzument', function (string $gap) {
    RoomReturnScene::undo($this);
    FakeModel::swap([firstReplyFromTurnAt($this, "assignment_returned_at + interval '{$gap}'"), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses()]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeFalse()
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);

    janaGetsNewReply($this);
})->with([
    'L3: ve stejné milisekundě, jakou nese událost' => '400 microseconds',
    'L2: mezi zápisem času a commitem' => '500 milliseconds',
]);

it('L1: tah na samém konci rezervy, kterou čas v události nezachytí, otevře konzument', function () {
    RoomReturnScene::undo($this);
    RoomReturnScene::returnedBetweenMilliseconds($this);
    FakeModel::swap([firstReplyFromTurnAt($this, "assignment_returned_at + interval '1 second'"), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses()]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeFalse()
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([]);

    janaGetsNewReply($this);
});

it('L2: tah založený až za rezervou odpoví a konzument na něj nesáhne', function () {
    RoomReturnScene::undo($this);
    FakeModel::swap([firstReplyFromTurnAt($this, "assignment_returned_at + interval '2 seconds'"), ReplyTurns::checkPasses()]);

    Turns::run($this->company, $this->jana->roomId);
    app(EventConsumers::class)->run();

    expect(RoomReturnScene::outbound($this))->toHaveCount(1)
        ->and(RoomReturnScene::outbound($this)[0]->status)->toBe(OutboundStatus::Queued)
        ->and(array_filter(array_column(Turns::all($this->company), 'reopened_at')))->toBe([]);
});

it('L2: po převzetí vrácení konzumentem rezerva neplatí a Jana dostane odpověď hned', function () {
    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();
    FakeModel::swap([firstReplyFromTurnAt($this, "assignment_return_settled_at + interval '1 millisecond'"), ReplyTurns::checkPasses()]);

    Turns::run($this->company, $this->jana->roomId);

    expect(Turns::outbound($this->company, $this->jana->roomId))->toHaveCount(1);
});
