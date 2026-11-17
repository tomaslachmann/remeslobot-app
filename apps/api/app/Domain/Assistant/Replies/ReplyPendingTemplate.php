<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Šablona k odpovědi, která čeká na kartě schválení (CONTEXT: Šablona zprávy, #630): zákazník hned
 * ví, že se mu Bára ozve, a nic nového neslyší, ani cenu. Zakladatel 8. 11. 2026, doslova: „„Ověřím
 * to a ozvu se“ (Recommended)“; po schválení dostane odpověď z karty. Věta je v rodě persony.
 */
final readonly class ReplyPendingTemplate extends MessageTemplate
{
    public const string NAME = 'reply_pending';

    public function name(): string
    {
        return self::NAME;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return $persona->gender->pick('Ráda to pro vás ověřím a ozvu se vám.', 'Rád to pro vás ověřím a ozvu se vám.');
    }

    /** Zákazník čeká na odpověď z karty, odpovědí to není (zakladatel 17. 11. 2026 k #529: „Taky nepočítat“). */
    public function turnOrigin(): InitiatedBy
    {
        return InitiatedBy::ReplyPending;
    }

    /** Odpověď tahu v rozhovoru jako šablona předání: na hovor ji Bára řekne v hovoru (#45). */
    public function partOfConversation(): bool
    {
        return true;
    }
}
