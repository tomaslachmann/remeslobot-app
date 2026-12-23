<?php

namespace App\Domain\Rooms\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Database\TransactionLock;

/**
 * Zakládání místností v akcích modulu (příchozí zpráva, později odchozí #36 a místnost
 * v aplikaci #43). Místnost není samostatný agregát: vzniká s první zprávou. Zámek do konce
 * transakce řadí souběžné zprávy téhož člověka nebo rozhovoru, takže vznikne jedna místnost.
 *
 * Pořadí zámků více místností: přesměrovaná místnost jde vždy před tou, do které vede. Kdo jde za přesměrováním,
 * zamyká {@see self::lockPath()}; kdo potřebuje víc místností najednou, {@see self::lockMany()}, která totéž pořadí drží
 * a místnosti, které na sebe nevedou, řadí podle klíče.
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
     * Zamkne místnost `$room`, načte ji znovu a jde za jejím přesměrováním ({@see self::lockCurrent()}); vrátí
     * místnost, do které teď vede. Pořadí od původní k současné drží i {@see self::lockMany()}.
     */
    public static function lockPath(ActionContext $context, Room $room): Room
    {
        self::lock($context, $room);
        $room->refresh();

        return self::lockCurrent($context, $room);
    }

    /**
     * Místnost, do které `$room` (zamčená a načtená volajícím) teď vede, pod zámkem. Cíl přesměrování se po zámku
     * načte znovu a jde se dál, dokud nevede nikam: zatímco akce čekala na zámek cíle, mohlo ho sloučení lidí
     * přesměrovat dál (#1112). Bez přesměrování vrátí `$room`. Převzetí zprávy jde stejně za místností zprávy
     * (`ClaimMessage`, #1113).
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

    /**
     * Zámky více místností: napřed přesměrované, pak ty, do kterých vedou (stejně jako {@see self::lockPath()}), v obou
     * skupinách podle klíče. Přesměrování má jeden krok ({@see MoveMessages::redirect()}).
     *
     * @param  list<Room>  $rooms
     */
    public static function lockMany(ActionContext $context, array $rooms): void
    {
        $order = [];
        foreach ($rooms as $room) {
            $order[self::key($context, $room)] = $room->assigned_room_id === null ? 1 : 0;
        }
        ksort($order, SORT_STRING);
        asort($order);
        foreach (array_keys($order) as $key) {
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
