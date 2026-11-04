<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\Result;
use App\Domain\Rooms\Screening\SenderScreen;

/**
 * Výsledek {@see Inbox::receive()}: zpráva v místnosti (i opakované doručení), odesílatel
 * vyřazený filtrem ({@see SenderScreen}), nebo odmítnutí podle vstupu ({@see MessageRejected}).
 */
final readonly class ReceivedMessage
{
    /**
     * @param  array<string, mixed>  $rejectionData
     */
    private function __construct(
        public ?string $messageId = null,
        public ?string $roomId = null,
        /** Kdo psal; `null` u skrytého nebo neplatného čísla. */
        public ?string $senderPersonId = null,
        /** Poskytovatel zprávu poslal znovu: vrací se ta uložená poprvé. */
        public bool $duplicate = false,
        /** Jméno filtru, který odesílatele vyřadil; zpráva se pak nikam neuložila. */
        public ?string $excludedBy = null,
        /** Kód odmítnutí (`provider_message_conflict`); nic se nezapsalo. */
        public ?string $rejected = null,
        public ?string $reason = null,
        public array $rejectionData = [],
    ) {}

    public static function stored(RoomMessage $message, bool $duplicate): self
    {
        return new self($message->id, $message->room_id, $message->author_person_id, $duplicate);
    }

    public static function excluded(string $screen): self
    {
        return new self(excludedBy: $screen);
    }

    public static function rejected(MessageRejected $rejection): self
    {
        return new self(rejected: $rejection->reasonCode, reason: $rejection->getMessage(), rejectionData: $rejection->data);
    }

    /**
     * Výsledek příkazu `ReceiveMessage`. Kód odmítnutí určí {@see Result::rejectionCode()};
     * příkaz verzi nenese, takže konflikt tu je chyba v kódu a skončí výjimkou.
     */
    public static function fromResult(Result $result): self
    {
        $data = $result->data;

        if (! $result->ok()) {
            unset($data['code']);

            return new self(rejected: $result->rejectionCode($result->outcome->value), reason: $result->reason, rejectionData: $data);
        }

        $string = fn (string $key) => is_string($data[$key] ?? null) ? $data[$key] : null;

        return new self($string('message_id'), $string('room_id'), $string('author_person_id'), ($data['duplicate'] ?? false) === true);
    }
}
