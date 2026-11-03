<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\InitiatedBy;

/**
 * Odchozí zpráva parťáka zákazníkovi, jak ji dostane port {@see OutboundMessages} (#36).
 * Skládá ji jen {@see CustomerOutbox} (hlídá architektonický test): obsah je šablona z kódu,
 * nebo schválená odpověď, nikdy volný text; oznámení AI, když ho zpráva nese, je její začátek.
 */
final readonly class OutboundMessage
{
    public function __construct(
        public string $companyId,
        public string $roomId,
        public string $channel,
        public MessageTemplate|ApprovedReply $content,
        public InitiatedBy $initiatedBy,
        public AssistantPersona $persona,
        /** Oznámení AI, kterým zpráva musí začínat; `null` = parťák už v kanálu psal. */
        public ?string $disclosure,
    ) {}

    /** Text zprávy s oznámením AI na začátku, když ho nese. */
    public function prefixed(string $body): string
    {
        return $this->disclosure === null ? $body : "{$this->disclosure} {$body}";
    }
}
