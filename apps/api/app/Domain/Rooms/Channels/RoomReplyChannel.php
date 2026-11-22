<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\RoomMessage;

/**
 * Kanál bez vlastní cesty k zákazníkovi (portál, #274): psaná odpověď na zprávu z něj jde kanálem, který
 * určí místnost, ne pevný {@see Channel::replyVia()}. Kanál to o sobě říká tím, že rozhraní implementuje;
 * jádro místností se podle jména kanálu nevětví. `replyVia()` zůstává zálohou, když místnost nic neurčí.
 */
interface RoomReplyChannel extends Channel
{
    /**
     * Kanál psané odpovědi na vstup `$inbound` z tohoto kanálu. Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function replyFor(RoomMessage $inbound): string;
}
