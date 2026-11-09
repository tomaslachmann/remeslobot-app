<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník místnosti: rozsah rozhovoru se zákazníkem (režim tahu) a zákazník akce nad zprávou
 * místnosti ({@see ConcernsCustomer}). Čte ve firmě z `CompanyContext::run()` volajícího;
 * místnost ani zprávu jiné firmy nenajde (404). `null` = místnost bez člověka (skryté číslo,
 * rozhovor u poskytovatele).
 */
final class RoomCustomer
{
    /** @throws ModelNotFoundException */
    public static function of(string $roomId): ?string
    {
        return RoomRedirect::resolve($roomId)->person_id;
    }

    /**
     * Smí Bára zákazníkovi místnosti psát: má člověka a není v režimu „mluvím jen já“ (invariant §1.3).
     *
     * @throws ModelNotFoundException
     */
    public static function reachable(string $roomId): bool
    {
        $personId = self::of($roomId);

        return $personId !== null && Person::query()->findOrFail($personId)->reply_mode !== ReplyMode::Silent;
    }

    /**
     * Kde je místnost teď a kdo v ní je, hromadně pro výpis návrhů (#547). `customer` je `null`
     * u místnosti bez člověka; identifikátory člověka jsou načtené předem. Místnost jiné firmy pod
     * RLS neexistuje a ve výsledku chybí.
     *
     * @param  list<string>  $roomIds  malými písmeny, jak je vrací databáze
     * @return array<string, array{room_id: string, customer: Person|null}> podle ID z `$roomIds`
     */
    public static function ofRooms(array $roomIds): array
    {
        $rooms = RoomRedirect::resolveMany($roomIds);
        $people = Person::query()->with('identifiers')
            ->whereIn('id', array_values(array_unique(array_filter(array_map(fn (Room $room) => $room->person_id, $rooms), is_string(...)))))
            ->get()->keyBy('id');

        return array_map(fn (Room $room) => [
            'room_id' => $room->id,
            'customer' => $room->person_id === null ? null : $people->get($room->person_id),
        ], $rooms);
    }

    /** ID místnosti člověka, kam se mu píše; `null`, když ji nemá, nebo je přesměrovaná jinam. */
    public static function roomIdOfPerson(string $personId): ?string
    {
        $room = Room::query()->where('person_id', $personId)->whereNull('assigned_room_id')->value('id');

        return is_string($room) ? $room : null;
    }

    /**
     * Místnosti lidí `$personIds`; člověk má nejvýš jednu, člověk bez ní chybí.
     *
     * @param  list<string>  $personIds
     * @return array<string, string> ID místnosti podle ID člověka
     */
    public static function roomIdsOfPeople(array $personIds): array
    {
        /** @var array<string, string> */
        return Room::query()->whereIn('person_id', $personIds)->pluck('id', 'person_id')->all();
    }

    /** @throws ModelNotFoundException */
    public static function ofMessage(string $messageId): ?string
    {
        return self::of(AggregateLookup::find(RoomMessage::class, $messageId)->room_id);
    }
}
