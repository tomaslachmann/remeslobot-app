<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Support\Registry\Named;

/**
 * Šablona zprávy (CONTEXT: Šablona zprávy): text zákazníkovi, který napsal kód, ne model
 * (invariant odchozí zprávy, návrh §1.3, ADR 0041). Je to třída s pevným textem; parametry
 * (persona, později oslovení řemeslníka) jsou typované, volný text šablona nebere. Jméno je
 * stálé id šablony v datech odchozí zprávy (`room_messages.template`).
 */
abstract readonly class MessageTemplate implements Named, OutboundContent
{
    abstract public function render(AssistantPersona $persona): string;

    public function text(AssistantPersona $persona): string
    {
        return $this->render($persona);
    }

    /** Šablona mluví za řemeslníka; v režimu „mluvím jen já“ smí jen ta, která předává. */
    public function allowedWhenSilent(): bool
    {
        return false;
    }

    /** Šablona je odpověď tahu v rozhovoru. */
    public function partOfConversation(): bool
    {
        return true;
    }

    public function references(): array
    {
        return ['template' => $this->name()];
    }
}
