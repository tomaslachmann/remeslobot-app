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

    /**
     * Aktuální místnosti k `$ids` pro výpis: jeden dotaz na krok přesměrování, ne na místnost.
     * Místnost, která ve firmě není, chybí.
     *
     * @param  list<string>  $ids  malými písmeny, jak je vrací databáze
     * @return array<string, Room> aktuální místnost podle ID z `$ids`
     */
    public static function resolveMany(array $ids): array
    {
        $current = array_combine($ids, $ids);
        $seen = [];
        $found = [];
        while ($current !== []) {
            $rooms = Room::query()->whereIn('id', array_values(array_unique($current)))->get()->keyBy('id');
            foreach ($current as $id => $roomId) {
                $room = $rooms->get($roomId);
                unset($current[$id]);
                if (isset($seen[$id][$roomId])) {
                    throw new LogicException('Cyklus přesměrování místností.');
                }
                $seen[$id][$roomId] = true;
                if ($room?->assigned_room_id !== null) {
                    $current[$id] = $room->assigned_room_id;
                } elseif ($room !== null) {
                    $found[$id] = $room;
                }
            }
        }

        return $found;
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
