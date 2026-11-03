<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersona;

/**
 * Obsah odchozí zprávy parťáka: šablona z kódu ({@see MessageTemplate}), nebo odpověď
 * schválená řemeslníkem ({@see ApprovedReply}); volný text ne (invariant §1.3). Odchozí zprávy
 * se podle druhu obsahu nevětví, jen se ho ptají.
 */
interface OutboundContent
{
    /**
     * Text zprávy bez oznámení AI.
     *
     * @throws Rejection `unrenderable_reply`, když obsah nejde složit
     */
    public function text(AssistantPersona $persona): string;

    /**
     * Smí zpráva odejít zákazníkovi v režimu „mluvím jen já“ (návrh §1.3)? Jen šablona
     * předání a to, co řemeslník sám schválil.
     */
    public function allowedWhenSilent(): bool;

    /**
     * Je zpráva odpověď parťáka přímo v rozhovoru (šablona tahu)? V hovoru ji neposílá hranice
     * psaně, řekne ji modul hovoru (#45). Psaná odpověď, kterou schválil řemeslník, ne.
     */
    public function partOfConversation(): bool;

    /**
     * Odkud obsah je, v datech zprávy: šablona (`template`), nebo návrh a kdo ho schválil
     * (`proposal_id`, `approved_by`).
     *
     * @return array{template?: string, proposal_id?: string, approved_by?: string}
     */
    public function references(): array;
}
