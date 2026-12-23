<?php

namespace App\Domain\Rooms\Outbound\Rechecks\CustomerWrote;

use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;

/**
 * Zákazník po zařazení zahajované zprávy napsal (v pořadí místnosti za ní): rozhovor je
 * otevřený a odpoví mu tah, urgence by ho předběhla. Zpráva neodejde. Moje rozhodnutí
 * (implementace): stačí jakákoli příchozí zpráva místnosti v kterémkoli kanálu. U zprávy, kterou
 * řemeslník potvrdil „Poslat i tak?“, se počítá jen to, co zákazník napsal po souhlasu (#685). Zprávu, kterou schválil na
 * kartě, to nezastaví: původ `tradesman` se nepřeověřuje (zakladatel 23. 12. 2026: „Odejde hned jako z rozhovoru (Doporučeno)“).
 */
final readonly class CustomerWroteRecheck implements Recheck
{
    public function __construct(private RoomTimeline $timeline, private Channels $channels, private MessageOrigins $origins) {}

    public function name(): string
    {
        return 'customer_wrote';
    }

    public function askOnRetry(): bool
    {
        return true;
    }

    public function stillValid(RoomMessage $message): bool
    {
        if ($message->initiated_by !== null && ! $this->origins->of($message->initiated_by)->rechecked()) {
            return true;
        }
        $channels = $this->channels->names();

        return $message->confirmed_at === null
            ? $this->timeline->inbound($message->room_id, $channels, $message->id, limit: 1) === []
            : ! $this->timeline->inboundSince($message->room_id, $channels, $message->confirmed_at);
    }
}
