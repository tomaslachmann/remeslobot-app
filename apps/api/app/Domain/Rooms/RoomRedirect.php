<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\AggregateLookup;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/** Přeloží staré ID místnosti na aktuální, výhradně v kontextu firmy. */
final class RoomRedirect
{
    /** Nenalezená nebo smazaná místnost není chyba na hranici odesílání. */
    public static function find(string $id): ?Room
    {
        try {
            return self::resolve($id);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    public static function resolve(string $id): Room
    {
        $seen = [];
        while (true) {
            $room = AggregateLookup::find(Room::class, $id);
            if (isset($seen[$room->id])) {
                throw new LogicException('Cyklus přesměrování místností.');
            }
            $seen[$room->id] = true;
            if ($room->assigned_room_id === null) {
                return $room;
            }
            $id = $room->assigned_room_id;
        }
    }
}
