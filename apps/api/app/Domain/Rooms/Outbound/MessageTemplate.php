<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Šablona zprávy (CONTEXT: Šablona zprávy): text zákazníkovi, který napsal kód, ne model
 * (invariant odchozí zprávy, návrh §1.3, ADR 0041). Je to třída s pevným textem; parametry
 * (persona, později oslovení řemeslníka) jsou typované, volný text šablona nebere. Jméno je
 * stálé id šablony v datech odchozí zprávy (`room_messages.template`).
 *
 * TODO(#215): část 2 převede poslední potomky (šablony termínů) na moduly registru
 * {@see Templates\MessageTemplates} s tvrzeními a tahle třída zmizí; nové šablony ji nedědí.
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

    /**
     * Výchozí šablona v rozhovoru neodpovídá (urgence Hlídače, zpráva na pokyn řemeslníka): po
     * hovoru jde psaně. Odpověď tahu (šablona předání) to přepíše (review #186, kolo 2, S2).
     */
    public function partOfConversation(): bool
    {
        return false;
    }

    /** Šablonu posílá parťák. */
    public function author(): AuthorKind
    {
        return AuthorKind::Assistant;
    }

    /** Výchozí šablona se drží okna firmy. */
    public function sendWindow(): string
    {
        return CompanyWindow::NAME;
    }

    public function validUntil(): ?CarbonImmutable
    {
        return null;
    }

    public function references(): array
    {
        return ['template' => $this->name()];
    }
}
