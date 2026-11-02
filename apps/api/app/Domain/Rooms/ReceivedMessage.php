<?php

namespace App\Domain\Rooms;

use App\Domain\Rooms\Screening\SenderScreen;

/**
 * Výsledek {@see Inbox::receive()}: zpráva v místnosti, nebo odesílatel vyřazený filtrem
 * ({@see SenderScreen}), jehož zprávu místnost nepřijala.
 */
final readonly class ReceivedMessage
{
    private function __construct(
        public ?string $messageId,
        public ?string $roomId,
        /** Kdo psal; `null` u skrytého nebo neplatného čísla. */
        public ?string $senderPersonId,
        /** Poskytovatel zprávu poslal znovu: vrací se ta uložená poprvé. */
        public bool $duplicate,
        /** Jméno filtru, který odesílatele vyřadil; zpráva se pak nikam neuložila. */
        public ?string $excludedBy,
    ) {}

    public static function stored(string $messageId, string $roomId, ?string $senderPersonId, bool $duplicate): self
    {
        return new self($messageId, $roomId, $senderPersonId, $duplicate, null);
    }

    public static function excluded(string $screen): self
    {
        return new self(null, null, null, false, $screen);
    }
}
