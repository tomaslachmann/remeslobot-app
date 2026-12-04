<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Actions\SettleQuarantine;
use App\Domain\Rooms\Channels\Channels;

/**
 * Karanténa přečetla příchozí zprávu, nebo ji uložila jako nepřečtenou ({@see SettleQuarantine}, #1758). Teprve teď na
 * zprávu kanálu s karanténou začne tah a v místnosti „mluvím jen já“ vznikne podnět, stejně jako u zprávy bez karantény
 * z {@see MessageReceived}. V logu je jen ID zprávy, ID místnosti a kanál; výsledek karantény ne (ADR 0040).
 */
final readonly class MessageScreened implements Cueing, StartsRoomTurn
{
    public function __construct(private Channels $channels) {}

    public function name(): string
    {
        return 'room.message_screened';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'room_message';
    }

    public function payload(): array
    {
        return [
            'room_id' => Field::id(),
            'channel' => Field::oneOf(...$this->channels->names()),
        ];
    }

    public function roomTurn(StoredEvent $event): RoomTurnStart
    {
        return MessageReceived::turnOf($event);
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        return MessageReceived::silentRoomCue($event);
    }
}
