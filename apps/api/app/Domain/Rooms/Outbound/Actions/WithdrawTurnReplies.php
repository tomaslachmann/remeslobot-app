<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * Stáhne zařazené odpovědi jednoho tahu v místnosti: tah psal i nad vstupy, které se vrácením
 * přiřazení odstěhovaly jinam (#692), takže odpověď nesmí odejít. Vrácení bere jen zařazené, co už
 * se předává nebo odešlo, nestáhne. Podle klíče zpráv, ten je odvozený z ID tahu.
 */
final readonly class WithdrawTurnReplies implements Action, Free
{
    public function __construct(public string $roomId, public string $turnId) {}

    public function handle(ActionContext $context): array
    {
        $room = AggregateLookup::find(Room::class, $this->roomId);
        RoomRecords::lock($context, $room);
        $messages = RoomMessage::query()->where('room_id', $room->id)->where('direction', MessageDirection::Outbound)
            ->where('status', OutboundStatus::Queued)->where('idempotency_key', 'like', TurnKey::ofTurn($this->turnId).'%')
            ->orderBy('id')->lock('for no key update')->get();

        foreach ($messages as $message) {
            StatusChange::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => UnassignRoom::REPLY_WITHDRAWN]);
        }

        return ['withdrawn_count' => $messages->count()];
    }
}
