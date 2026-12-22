<?php

namespace App\Domain\Rooms\Internal;

use App\Domain\People\Merge\PersonMerge;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * Čím je příchozí zpráva táž: kanál, autor, místnost a obsah. Opakované doručení se stejným
 * ID poskytovatele se pozná jen tehdy, když sedí všechno; jinak jde o kolizi ID (stejný
 * princip jako `InvocationLog::assertSameCommand`).
 *
 * Místnost směrované zprávy (`routed`, {@see InboundRoute}) plyne z odesílatele a zakázek v okamžiku přijetí. Mezi doručeními
 * se může změnit (kontaktní osoba přibyla, ubyla), proto se u ní neporovnává: poznal by se rozdíl zakázek, ne zpráv.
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
        private bool $routed = false,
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
        return $stored->channel === $this->channel
            && $stored->author_kind === $this->authorKind
            && self::sameId($stored->author_person_id, $this->authorPersonId)
            && $stored->body === $this->body
            && $this->sameRoom($room);
    }

    private function sameRoom(Room $room): bool
    {
        return ($this->routed && $this->authorPersonId !== null)
            || (self::sameId($room->person_id, $this->roomPersonId) && $room->conversation_key === $this->roomKey());
    }

    /**
     * UUID z databáze je malými písmeny, od adaptéru nemusí. Po sloučení lidí (#1112) je táž zpráva i od sloučeného
     * člověka, nebo z jeho staré místnosti: oba se porovnají přes přesměrování ({@see PersonMerge::currentId()}).
     */
    private static function sameId(?string $stored, ?string $expected): bool
    {
        if ($stored === null || $expected === null) {
            return $stored === $expected;
        }

        return strtolower($stored) === strtolower($expected) || PersonMerge::currentId($stored) === PersonMerge::currentId($expected);
    }
}
