<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\JobChoice\JobChoice;

/**
 * Zpráva kontaktní osoby, která čekala na výběr zakázky ({@see JobChoice}, #137), je v místnosti, kam patří: u zákazníka
 * zakázky, nebo zůstala v její vlastní. Teprve teď na ni začne tah a v místnosti „mluvím jen já“ vznikne podnět, stejně jako
 * u zprávy z {@see MessageReceived}. V logu je jen ID zprávy, ID místnosti a kanál (ADR 0040).
 */
final readonly class MessagePlaced implements Cueing, StartsRoomTurn
{
    public function __construct(private Channels $channels) {}

    public function name(): string
    {
        return 'room.message_placed';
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
