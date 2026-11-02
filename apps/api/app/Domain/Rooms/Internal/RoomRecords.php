<?php

namespace App\Domain\Rooms\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Rooms\Room;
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
     * Místnost bez člověka (skryté nebo neplatné číslo). S klíčem rozhovoru se znovu použije
     * místnost téhož rozhovoru, bez něj má každá zpráva vlastní.
     */
    public static function withoutPerson(ActionContext $context, ?string $conversationKey): Room
    {
        if ($conversationKey === null) {
            return Room::query()->create(['person_id' => null]);
        }

        TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:conversation:{$conversationKey}");

        return Room::query()->firstOrCreate(['conversation_key' => $conversationKey]);
    }
}
