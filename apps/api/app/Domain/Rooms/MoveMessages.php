<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\ActionContext;
use App\Domain\Rooms\Internal\RoomRecords;
use Illuminate\Support\Facades\DB;

/** Přesun v transakci volající akce. */
final class MoveMessages
{
    public static function between(ActionContext $context, Room $from, Room $to): void
    {
        RoomRecords::lockPair($context, $from, $to);
        // TODO(#296): výmaz musí nejdřív vypořádat všechny tři vazby místností (assigned_room_id, origin_room_id, dispatched_room_id) i zprávy bez autora.
        // TODO(#669): ověřit přístup relace výlohy po přiřazení a zabránit úniku historie.
        // TODO(#240): sloučení lidí před zámky místností musí sdílet zámek nastavení odchozích zpráv.
        RoomMessage::query()->where('room_id', $from->id)->update([
            'origin_room_id' => DB::raw('coalesce(origin_room_id, room_id)'),
            'room_id' => $to->id,
            'excluded_from_turn' => true,
        ]);
    }
}
