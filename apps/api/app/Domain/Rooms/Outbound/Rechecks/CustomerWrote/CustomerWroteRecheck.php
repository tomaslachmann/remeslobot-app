<?php

namespace App\Domain\Rooms\Outbound\Rechecks\CustomerWrote;

use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;

/**
 * Zákazník po zařazení zahajované zprávy napsal (v pořadí místnosti za ní): rozhovor je
 * otevřený a odpoví mu tah, urgence by ho předběhla. Zpráva neodejde. Moje rozhodnutí
 * (implementace): stačí jakákoli příchozí zpráva místnosti v kterémkoli kanálu.
 */
final readonly class CustomerWroteRecheck implements Recheck
{
    public function __construct(private RoomTimeline $timeline, private Channels $channels) {}

    public function name(): string
    {
        return 'customer_wrote';
    }

    public function stillValid(RoomMessage $message): bool
    {
        return $this->timeline->inbound($message->room_id, $this->channels->names(), $message->id, limit: 1) === [];
    }
}
