<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * „Dluží se šablona“ přes tah (#227 předstupeň, review #1277 S1 a L3): šablona předání k téže zprávě zákazníka
 * v dalším tahu po vrácení přiřazení (#692, případ 1 z `RoomUnassignmentSettlementTest`). Tah psal i nad Petrovými
 * zprávami, poslední vstup je Janin, takže nový tah nad Janou odpovídá na tutéž zprávu.
 *
 * | Šablona prvního tahu | Nový tah na tutéž zprávu |
 * |---|---|
 * | stažená vrácením přiřazení (`room_unassigned`) | šablonu pošle znovu, Jana není bez reakce |
 * | vrácená řemeslníkem | šablonu znovu nepošle, řemeslník rozhodl |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    RoomReturnScene::build($this);
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    // Oba tahy model nevyřeší a skončí zálohou: šablona předání na poslední Janin vstup.
    FakeModel::swap([Reply::withText('Nevím.'), ReplyTurns::forcedFails(), Reply::withText('Nevím.'), ReplyTurns::forcedFails()]);
    Turns::run($this->company, $this->jana->roomId);
});

/** @return list<array{OutboundStatus|null, string|null, string|null}> stav, důvod a zpráva zákazníka šablon předání v Janině místnosti */
function owedTurnHandoffs(mixed $test): array
{
    $handoffs = array_filter(RoomReturnScene::outbound($test), fn (RoomMessage $message) => $message->template === HandoffTemplate::NAME);

    return array_values(array_map(fn (RoomMessage $message) => [$message->status, $message->status_reason, $message->reply_to_id], $handoffs));
}

it('šablona stažená vrácením přiřazení se nepočítá: nový tah na tutéž zprávu ji pošle znovu', function () {
    [[, , $replyTo]] = owedTurnHandoffs($this);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();
    Turns::run($this->company, $this->jana->roomId);

    expect(Turns::all($this->company))->toHaveCount(2)
        ->and(owedTurnHandoffs($this))->toBe([
            [OutboundStatus::Withdrawn, UnassignRoom::REPLY_WITHDRAWN, $replyTo],
            [OutboundStatus::Queued, null, $replyTo],
        ]);
});

it('šablona vrácená řemeslníkem je pokus: nový tah na tutéž zprávu ji znovu nepošle', function () {
    [$handoff] = array_values(array_filter(RoomReturnScene::outbound($this), fn (RoomMessage $message) => $message->template === HandoffTemplate::NAME));
    expect(Outbound::undo($this->company, $handoff->id)->ok())->toBeTrue();

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();
    Turns::run($this->company, $this->jana->roomId);

    expect(Turns::all($this->company))->toHaveCount(2)
        ->and(owedTurnHandoffs($this))->toBe([[OutboundStatus::Undone, null, $handoff->reply_to_id]]);
});
