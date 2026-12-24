<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\AggregateLookup;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Místnosti bez člověka, které řemeslník přiřadil do místnosti `$roomId`, od naposledy přiřazené: jejich přiřazení
     * jde vrátit (#479). Místnost sloučeného člověka mezi nimi není, sloučení se nevrací (#1112).
     *
     * @return list<Room>
     */
    public static function assignedTo(string $roomId): array
    {
        return array_values(Room::query()->where('assigned_room_id', $roomId)->whereNull('person_id')
            ->orderByRaw('assigned_at desc nulls last')->orderByDesc('id')->get()->all());
    }

    /**
     * Místnosti člověka místnosti `$current`: ona sama a místnosti lidí, kteří se do něj sloučili (#1112). Místnosti
     * bez člověka, které mu řemeslník přiřadil ({@see self::assignedTo()}), mezi nimi nejsou. Stačí jeden krok,
     * sloučení nechává přesměrování vést rovnou do výsledné místnosti ({@see MoveMessages::redirect()}).
     *
     * @return list<string>
     */
    public static function personRooms(Room $current): array
    {
        /** @var list<string> $merged */
        $merged = Room::query()->where('assigned_room_id', $current->id)->whereNotNull('person_id')->pluck('id')->all();

        return [$current->id, ...$merged];
    }

    /**
     * Místnosti, které teď vedou k člověku `$personId`: jeho vlastní, když sama nevede jinam, a všechny do ní přesměrované.
     * SQL dvojče {@see self::resolve()}, mění se spolu; stačí jeden krok ({@see MoveMessages::redirect()}).
     *
     * @return Builder<Room>
     */
    public static function leadingTo(string $personId): Builder
    {
        $current = Room::query()->where('person_id', $personId)->whereNull('assigned_room_id')->select('id');

        return Room::query()->where(fn (Builder $room) => $room->whereIn('id', $current)->orWhereIn('assigned_room_id', $current));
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
