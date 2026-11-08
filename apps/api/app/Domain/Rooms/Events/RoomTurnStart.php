<?php

namespace App\Domain\Rooms\Events;

/** Tah parťáka nad místností, který událost žádá ({@see StartsRoomTurn}). */
final readonly class RoomTurnStart
{
    /**
     * @param  list<string>  $channels  kanály vstupů, podle nich se vybere režim tahu
     * @param  list<string>  $reopenedInputIds  vstupy, které skončený tah vzal, ale odpověď na ně neodešla
     */
    public function __construct(
        public string $roomId,
        public array $channels,
        public array $reopenedInputIds = [],
    ) {}
}
