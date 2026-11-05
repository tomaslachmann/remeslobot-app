<?php

namespace App\Domain\Rooms;

use Illuminate\Support\Facades\DB;

/** Přesun v transakci volající akce, která drží zámky obou místností. */
final class MoveMessages
{
    public static function between(Room $from, Room $to): void
    {
        // TODO(#240): stejné přesunutí použije i sloučení lidí.
        RoomMessage::query()->where('room_id', $from->id)->update([
            'origin_room_id' => DB::raw('coalesce(origin_room_id, room_id)'),
            'room_id' => $to->id,
        ]);
    }
}
