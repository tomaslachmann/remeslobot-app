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

    /** @throws ModelNotFoundException */
    public static function ofMessage(string $messageId): ?string
    {
        return self::of(AggregateLookup::find(RoomMessage::class, $messageId)->room_id);
    }
}
