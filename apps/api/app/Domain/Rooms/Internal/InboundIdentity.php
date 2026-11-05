<?php

namespace App\Domain\Rooms\Internal;

use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * Čím je příchozí zpráva táž: kanál, autor, místnost a obsah. Opakované doručení se stejným
 * ID poskytovatele se pozná jen tehdy, když sedí všechno; jinak jde o kolizi ID (stejný
 * princip jako `InvocationLog::assertSameCommand`).
 */
final readonly class InboundIdentity
{
    public function __construct(
        public string $channel,
        public AuthorKind $authorKind,
        public ?string $authorPersonId,
        public ?string $roomPersonId,
        private ?string $conversationKey,
        public string $body,
    ) {}

    /**
     * Uložený klíč místnosti bez člověka ({@see RoomRecords::conversationKey()}). Místnost
     * člověka klíč nemá.
     */
    public function roomKey(): ?string
    {
        return $this->roomPersonId === null ? RoomRecords::conversationKey($this->channel, $this->conversationKey) : null;
    }

    public function matches(RoomMessage $stored, Room $room): bool
    {
        // TODO(#240): sloučení lidí musí zachovat shodu identit i po přesměrování původního autora.
        return $stored->channel === $this->channel
            && $stored->author_kind === $this->authorKind
            && self::sameId($stored->author_person_id, $this->authorPersonId)
            && self::sameId($room->person_id, $this->roomPersonId)
            && $room->conversation_key === $this->roomKey()
            && $stored->body === $this->body;
    }

    /** UUID z databáze je malými písmeny, od adaptéru nemusí. */
    private static function sameId(?string $stored, ?string $expected): bool
    {
        return $stored === null || $expected === null ? $stored === $expected : strtolower($stored) === strtolower($expected);
    }
}
