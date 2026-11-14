<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;

/**
 * Okno na vrácení odchozí zprávy (ADR 0038, 0041): mail a SMS 1 minuta (rozhodnutí zakladatele
 * 3. 11. 2026, bod 1), kanál bez okna ({@see Channel::undoable()}: výloha, hovor) hned. Jediný
 * výpočet pro první zařazení i pro nový pokus („Poslat znovu“ i „Poslat i tak“ po stropu, #752).
 * Konec okna je `dispatch_after`, podle něj čte dispečer i {@see UndoDeadline}
 * ({@see RoomMessage::dueAt()}).
 */
final readonly class UndoWindow
{
    /** Délka okna u kanálu, který ho má. */
    public const int SECONDS = 60;

    public function __construct(private Channels $channels) {}

    /** Od kdy smí dispečer vzít zprávu kanálu `$channel` zařazenou v `$now`. */
    public function endsAt(string $channel, CarbonImmutable $now): CarbonImmutable
    {
        return $this->channels->get($channel)->undoable() ? $now->addSeconds(self::SECONDS) : $now;
    }
}
