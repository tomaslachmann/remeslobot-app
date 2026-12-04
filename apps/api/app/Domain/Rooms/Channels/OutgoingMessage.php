<?php

namespace App\Domain\Rooms\Channels;

/**
 * Odchozí zpráva, jak ji dostane {@see Transport}: složený text, komu patří a odkud psal. Adresu
 * (číslo, e-mail) si modul kanálu dohledá u člověka sám.
 */
final readonly class OutgoingMessage
{
    public function __construct(
        public string $companyId,
        public string $messageId,
        public string $roomId,
        public ?string $personId,
        public string $body,
        /** Reference pokusu u poskytovatele (`{message_id}:{attempt}`): podle ní se dohledává. */
        public string $reference,
        /** Identifikátor, ze kterého přišla zpráva, na kterou odpovídá (číslo SMS, volající, #1037); jinak `null`. */
        public ?string $senderIdentifierId = null,
    ) {}
}
