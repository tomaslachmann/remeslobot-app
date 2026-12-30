<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\JobChoice\JobChoice;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Room;

/**
 * Zprávy čekající v místnosti `$roomId` na výběr zakázky ({@see JobChoice}, #137) v ní zůstanou a Bára je vyřídí tam:
 * o žádnou z nabídnutých zakázek nejde, nebo se otázka už nemá na co ptát.
 */
final readonly class ReleaseAwaitingMessages implements Action, Free
{
    public function __construct(public string $roomId) {}

    public function handle(ActionContext $context): array
    {
        $room = RoomRecords::lockPath($context, AggregateLookup::find(Room::class, $this->roomId));

        return ['room_id' => $room->id, 'message_ids' => MoveMessages::awaiting($context, $room, $room)];
    }
}
