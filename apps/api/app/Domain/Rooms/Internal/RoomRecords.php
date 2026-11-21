<?php

namespace App\Domain\Rooms\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Database\TransactionLock;

/**
 * Zakládání místností v akcích modulu (příchozí zpráva, později odchozí #36 a místnost
 * v aplikaci #43). Místnost není samostatný agregát: vzniká s první zprávou. Zámek do konce
 * transakce řadí souběžné zprávy téhož člověka nebo rozhovoru, takže vznikne jedna místnost.
 */
final class RoomRecords
{
    private const string LOCK_SCOPE = 'room';

    /** Místnost člověka; když ještě nemá, vznikne. */
    public static function forPerson(ActionContext $context, string $personId): Room
    {
        TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:person:{$personId}");

        return Room::query()->firstOrCreate(['person_id' => $personId]);
    }

    /**
     * Místnost bez člověka (skryté nebo neplatné číslo). S klíčem rozhovoru u poskytovatele
     * (`call_id`, vlákno mailu) se znovu použije místnost téhož rozhovoru v kanálu, bez něj
     * má každá zpráva vlastní.
     */
    public static function withoutPerson(ActionContext $context, string $channel, ?string $conversationKey): Room
    {
        $key = self::conversationKey($channel, $conversationKey);

        if ($key === null) {
            return Room::query()->create(['person_id' => null]);
        }

        TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:conversation:{$key}");

        return Room::query()->firstOrCreate(['conversation_key' => $key]);
    }

    /**
     * Zámek existující místnosti do konce transakce, týž, pod kterým do ní píše příjem
     * (člověk, rozhovor), takže odchozí zpráva (#36) dostane pořadí místnosti jako příchozí.
     */
    public static function lock(ActionContext $context, Room $room): void
    {
        TransactionLock::acquire(self::LOCK_SCOPE, self::key($context, $room));
    }

    /**
     * Místnost, do které `$room` (zamčená a načtená volajícím) teď vede, pod zámkem. Cíl přesměrování se po zámku
     * načte znovu a jde se dál, dokud nevede nikam: zatímco akce čekala na zámek cíle, mohlo ho sloučení lidí
     * přesměrovat dál (#1112). Bez přesměrování vrátí `$room`.
     *
     * TODO(#1113): `ClaimMessage` místnost zprávy po zámku znovu nenačítá. Stačí jedno přiřazení a jedno sloučení:
     * převzetí zamkne původ H, čeká na místnost X, mezitím sloučení přesune zprávu X→Y a převezme ji bez zámku Y.
     */
    public static function lockCurrent(ActionContext $context, Room $room): Room
    {
        while ($room->assigned_room_id !== null) {
            $room = RoomRedirect::resolve($room->assigned_room_id);
            self::lock($context, $room);
            $room->refresh();
        }

        return $room;
    }

    public static function lockPair(ActionContext $context, Room $first, Room $second): void
    {
        self::lockMany($context, [$first, $second]);
    }

    /** @param list<Room> $rooms */
    public static function lockMany(ActionContext $context, array $rooms): void
    {
        $keys = array_map(fn (Room $room) => self::key($context, $room), $rooms);
        sort($keys, SORT_STRING);
        foreach (array_unique($keys) as $key) {
            TransactionLock::acquire(self::LOCK_SCOPE, $key);
        }
    }

    private static function key(ActionContext $context, Room $room): string
    {
        $key = match (true) {
            $room->person_id !== null => "person:{$room->person_id}",
            $room->conversation_key !== null => "conversation:{$room->conversation_key}",
            default => "room:{$room->id}",
        };

        return "{$context->companyId()}:{$key}";
    }

    /**
     * Uložený tvar klíče rozhovoru: `{kanál}:` a otisk klíče (SHA-256), takže délka ani tvar
     * klíče od poskytovatele nevadí. Prázdný klíč nebo samé mezery nejsou žádný rozhovor.
     */
    public static function conversationKey(string $channel, ?string $conversationKey): ?string
    {
        return $conversationKey === null || trim($conversationKey) === '' ? null : $channel.':'.hash('sha256', $conversationKey);
    }
}
