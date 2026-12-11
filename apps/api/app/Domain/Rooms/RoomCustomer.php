<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use Carbon\CarbonImmutable;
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
     * Člověk místnosti (po přesměrování), nebo `null` u místnosti bez člověka.
     *
     * @throws ModelNotFoundException
     */
    public static function person(string $roomId): ?Person
    {
        $personId = self::of($roomId);

        return $personId === null ? null : Person::query()->findOrFail($personId);
    }

    /**
     * Smí Bára zákazníkovi místnosti psát: má člověka a není v režimu „mluvím jen já“ (invariant §1.3).
     *
     * @throws ModelNotFoundException
     */
    public static function reachable(string $roomId): bool
    {
        $person = self::person($roomId);

        return $person !== null && ! self::silentPerson($person);
    }

    /**
     * Je zákazník místnosti v režimu „mluvím jen já“: dostane jen šablonu předání a odpověď Báry jde
     * řemeslníkovi jako návrh (invariant §1.3, #1071). Místnost bez člověka v režimu není.
     *
     * @throws ModelNotFoundException
     */
    public static function silent(string $roomId): bool
    {
        $person = self::person($roomId);

        return $person !== null && self::silentPerson($person);
    }

    /**
     * Řekl zákazník místnosti „nepište mi“ (zákaz kontaktu, #1038): Bára mu sama nepíše žádným kanálem, odpovídat mu smí.
     * Místnost bez člověka zákaz nemá. Odpověď zákazníkovi zákaz nedrží, proto o něm {@see self::reachable()} neví;
     * co drží, rozhoduje původ zprávy na hranici odchozích zpráv.
     *
     * @throws ModelNotFoundException
     */
    public static function refused(string $roomId): bool
    {
        $personId = self::of($roomId);

        return $personId !== null && self::personRefused($personId);
    }

    /** Řekl člověk `$personId` „nepište mi“ (#1038)? Jediné místo pravidla pro místnost i člověka, který ji ještě nemá. */
    public static function personRefused(string $personId): bool
    {
        return Person::query()->find($personId)?->contact_refused === true;
    }

    /** Je člověk v režimu „mluvím jen já“? Jediné místo pravidla pro bránu i hranici odchozích zpráv. */
    public static function silentPerson(Person $person): bool
    {
        return $person->reply_mode === ReplyMode::Silent;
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

    /**
     * Kdy lidem `$personIds` naposledy přišla zpráva do jejich místnosti, od kohokoli z nich (i od
     * kontaktní osoby), jedním dotazem pro všechny; člověk bez místnosti nebo bez příchozí zprávy chybí.
     *
     * @param  list<string>  $personIds
     * @return array<string, CarbonImmutable> podle ID člověka
     */
    public static function lastInboundOfPeople(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $rows = RoomMessage::query()->toBase()->join('rooms', 'rooms.id', '=', 'room_messages.room_id')
            ->whereIn('rooms.person_id', $personIds)->where('room_messages.direction', MessageDirection::Inbound->value)
            ->groupBy('rooms.person_id')->selectRaw('rooms.person_id, max(room_messages.created_at) as written_at')->get();
        $last = [];

        foreach ($rows as $row) {
            if (is_string($row->person_id) && is_string($row->written_at)) {
                $last[$row->person_id] = CarbonImmutable::parse($row->written_at);
            }
        }

        return $last;
    }

    /** @throws ModelNotFoundException */
    public static function ofMessage(string $messageId): ?string
    {
        return self::of(AggregateLookup::find(RoomMessage::class, $messageId)->room_id);
    }
}
