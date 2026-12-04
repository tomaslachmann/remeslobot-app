<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\QuarantinedChannel;
use App\Domain\Rooms\RoomRedirect;

/**
 * Do místnosti přišla zpráva. V logu je jen ID zprávy (agregát), ID místnosti a kanál;
 * obsah, odesílatel ani jeho číslo ne (ADR 0040). Kdo psal, se čte z `room_messages`.
 *
 * Nad zprávou se parťák zamyslí jen v místnosti „mluvím jen já“: jinak na ni odpovídá tah. Zprávu kanálu s karanténou
 * ({@see QuarantinedChannel}) přečte nejdřív karanténa v jobu: tah i podnět na ni vzniknou až z `room.message_screened`
 * ({@see MessageScreened}, #1758), ať model nečte zprávu před karanténou. Podnět po
 * tahu `customer`, který skončil předáním, vzniká z `proposal.raised` s předáním (#522): v okamžiku
 * téhle události tah ještě neběžel, takže se to z ní poznat nedá.
 */
final readonly class MessageReceived implements Cueing, StartsRoomTurn
{
    public function __construct(private Channels $channels) {}

    public function name(): string
    {
        return 'room.message_received';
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

    public function roomTurn(StoredEvent $event): ?RoomTurnStart
    {
        return $this->awaitsQuarantine($event) ? null : self::turnOf($event);
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        return $this->awaitsQuarantine($event) ? null : self::silentRoomCue($event);
    }

    /** Tah nad místností a kanálem zprávy z události s payloadem `room_id` a `channel` (i {@see MessageScreened}). */
    public static function turnOf(StoredEvent $event): RoomTurnStart
    {
        /** @var array{room_id: string, channel: string} $payload schéma typu události */
        $payload = $event->payload;

        return new RoomTurnStart($payload['room_id'], [$payload['channel']]);
    }

    /** Podnět místnosti „mluvím jen já“ z události s payloadem `room_id` (i {@see MessageScreened}). */
    public static function silentRoomCue(StoredEvent $event): ?CueSubject
    {
        /** @var array{room_id: string} $payload schéma typu události */
        $payload = $event->payload;
        $room = RoomRedirect::find($payload['room_id']);
        $person = $room?->person_id === null ? null : Person::query()->find($room->person_id);

        return $room !== null && $person?->reply_mode === ReplyMode::Silent ? CueSubject::room($room->id) : null;
    }

    /** Zprávu kanálu s karanténou přečte nejdřív job karantény; podle kanálu, ne podle stavu, ať se tah ani podnět nezdvojí. */
    private function awaitsQuarantine(StoredEvent $event): bool
    {
        /** @var array{channel: string} $payload schéma typu události */
        $payload = $event->payload;

        return $this->channels->find($payload['channel']) instanceof QuarantinedChannel;
    }
}
