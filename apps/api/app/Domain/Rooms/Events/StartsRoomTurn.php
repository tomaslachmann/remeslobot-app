<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\StoredEvent;

/**
 * Typ události, po které má parťák odpovídat v místnosti. Typ sám říká, ve které a na které
 * kanály, takže spouštění tahu se podle druhu události nevětví. Čte ve firmě z
 * `CompanyContext::run()` konzumenta.
 */
interface StartsRoomTurn extends EventType
{
    public function roomTurn(StoredEvent $event): ?RoomTurnStart;
}
