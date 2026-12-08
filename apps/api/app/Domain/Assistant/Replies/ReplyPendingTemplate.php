<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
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

    /**
     * Oblast zpráv výslovně (#1613): stejné zařazení jako dřív, kdy ho dávala výchozí hodnota `MessageTemplate::area()`.
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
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
}
