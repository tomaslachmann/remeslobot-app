<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;

/**
 * Do kdy jde odchozí zprávu vrátit (#464): nejdřívější okamžik, kdy ji smí dispečer vzít
 * k odeslání ({@see RoomMessage::dueAt()}), tedy konec okna na vrácení, u zprávy držené tichými
 * hodinami jejich konec. Mobil podle něj u čekající zprávy ukáže „Vrátit“ ({@see UndoMessage}).
 */
final readonly class UndoDeadline
{
    public function __construct(private Channels $channels) {}

    /**
     * Konec okna na vrácení zprávy `$message`. Má ho jen zpráva, která čeká ve frontě, a to kanálem
     * s oknem na vrácení ({@see Channel::undoable()}: mail a SMS), nebo držená tichými hodinami
     * i výlohou (třeba „Ráno v …“, #465); jinak `null`.
     */
    public function of(RoomMessage $message): ?CarbonImmutable
    {
        return $message->status === OutboundStatus::Queued && ($message->held_until !== null || $this->channels->get($message->channel)->undoable())
            ? $message->dueAt()
            : null;
    }
}
