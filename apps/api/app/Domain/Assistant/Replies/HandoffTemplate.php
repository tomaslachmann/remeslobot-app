<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Šablona předání (CONTEXT: Šablona zprávy): zákazník se dozví, že odpověď dá řemeslník sám
 * a parťák mu to napíše. Text podle CONTEXT a ADR 0033, místo jména řemeslníka zatím
 * „řemeslník“: oslovení (jméno, rod) zakladatel nerozhodl, přibude jako tvrzení šablony.
 * Věta je v rodě neutrální, persona ji zatím nemění. Žádné tvrzení nevyžaduje.
 */
final readonly class HandoffTemplate extends MessageTemplate
{
    public const string NAME = 'handoff';

    public function name(): string
    {
        return self::NAME;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return 'Tohle vám řekne řemeslník sám, napíšu mu to.';
    }

    /** Předání smí ven i v režimu „mluvím jen já“: nic za řemeslníka neříká (návrh §1.3). */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    /** Předání je odpověď tahu v rozhovoru: na hovor ho Bára řekne v hovoru (#45). */
    public function partOfConversation(): bool
    {
        return true;
    }
}
