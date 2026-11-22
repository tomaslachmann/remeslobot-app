<?php

namespace App\Domain\Rooms\Channels;

/**
 * Kanál bez vlastní cesty k zákazníkovi (portál, #274): psaná odpověď na zprávu z něj jde kanálem, kterým autor
 * zprávy naposledy psal jinudy, převedeným přes jeho {@see Channel::replyVia()}; vlastní `replyVia()` je záloha,
 * když autor jinudy nepsal. Pravidlo drží `CustomerOutbox`, kanál to o sobě jen říká tím, že rozhraní
 * implementuje; jádro místností se podle jména kanálu nevětví.
 */
interface RoomReplyChannel extends Channel {}
