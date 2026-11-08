<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Rooms\ReturnedAssignment;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomTimeline;

/**
 * Konzument převzal vrácení přiřazení: odteď je každý nový tah nad cílovou místností založený až
 * nad tím, co v ní zbylo, takže rezerva {@see ReturnedAssignment} pro něj už neplatí (#692).
 */
final readonly class SettleAssignmentReturn implements Action, Free
{
    public function __construct(public string $roomId) {}

    public function handle(ActionContext $context): array
    {
        Room::query()->whereKey($this->roomId)->update(['assignment_return_settled_at' => app(RoomTimeline::class)->clock()->format('Y-m-d H:i:s.uP')]);

        return ['room_id' => $this->roomId];
    }
}
