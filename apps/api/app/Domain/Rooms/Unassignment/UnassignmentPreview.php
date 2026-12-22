<?php

namespace App\Domain\Rooms\Unassignment;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomRedirect;

/**
 * Náhled vrácení přiřazení pro potvrzení v aplikaci (#479): co by se stalo teď, ve tvaru výsledku vrácení. Nic
 * nezapíše ani nezamkne; mezi náhledem a vrácením může zpráva odejít, proto platí až výsledek vrácení.
 */
final class UnassignmentPreview
{
    /**
     * @return array{room_id: string, target_room_id: string, moved_count: int, sent_ids: list<string>, possibly_sent_ids: list<string>, withdrawn_ids: list<string>}
     *
     * @throws Rejection
     */
    public static function of(string $roomId): array
    {
        $source = AggregateLookup::find(Room::class, $roomId);
        ReturnedMessages::requireAssigned($source);
        $target = RoomRedirect::resolve($source->id);

        return ReturnedMessages::of($source, $target, lock: false)
            ->summary($source, $target, ReturnedMessages::returning($source, $target)->count());
    }
}
