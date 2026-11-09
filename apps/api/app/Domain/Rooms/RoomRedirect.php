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
     * ID místností, které jsou teď jedna: aktuální místnost (první) a všechny, které do ní přes
     * přesměrování vedou. Po vrácení přiřazení už k nim místnost nepatří. Čte ve firmě z kontextu;
     * zmizelá místnost je spojená jen sama se sebou.
     *
     * @return list<string>
     */
    public static function merged(string $id): array
    {
        $current = self::find($id);
        if ($current === null) {
            return [$id];
        }

        $merged = $frontier = [$current->id];
        while ($frontier !== []) {
            /** @var list<string> $frontier */
            $frontier = Room::query()->whereIn('assigned_room_id', $frontier)->pluck('id')->all();
            $merged = [...$merged, ...$frontier];
        }

        return $merged;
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
