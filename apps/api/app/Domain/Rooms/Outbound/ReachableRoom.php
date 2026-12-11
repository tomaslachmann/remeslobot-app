<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\RoomCustomer;

/**
 * Jediná definice „zákazníkovi teď je kudy napsat“ (#1599, #1602): člověk má místnost a ta má kanál pro odpověď
 * ({@see CustomerOutbox::offer()}). Čte ji nabídka termínu kartou (`offer_appointment`), karta se zrušením termínu
 * i zrušení termínu bez zprávy, které bez kanálu zákazník stejně dostat nemůže. Čte ve firmě volajícího (RLS).
 *
 * TODO(#1926): zákazník bez místnosti, který má zapsaný kontakt, je tu dál nedosažitelný; zpráva s odkazem do portálu
 * už jde přes {@see PersonContact} (#1921), termíny a zpráva z věty ještě ne.
 */
final readonly class ReachableRoom
{
    public function __construct(private CustomerOutbox $outbox) {}

    /** Místnost člověka `$personId`, kudy mu teď jde napsat, nebo `null`. */
    public function of(?string $personId): ?string
    {
        $room = $personId === null ? null : RoomCustomer::roomIdOfPerson($personId);

        return $room !== null && $this->outbox->offer($room)->replyChannel !== null ? $room : null;
    }
}
