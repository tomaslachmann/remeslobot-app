<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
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
        return AggregateLookup::find(Room::class, $roomId)->person_id;
    }

    /** @throws ModelNotFoundException */
    public static function ofMessage(string $messageId): ?string
    {
        return self::of(AggregateLookup::find(RoomMessage::class, $messageId)->room_id);
    }
}
