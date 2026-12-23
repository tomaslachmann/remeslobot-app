<?php

namespace App\Domain\Appointments\Releases;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;

/**
 * Omluva a dva jiné volné časy po uvolnění termínu (#41, #230; #27 bod 8: „Uvolnit hned + Bára
 * nabídne časy“; zakladatel 5. 11. 2026: „Omluva se dvěma časy sama (Recommended)“). Proč termín nevyšel (prohraná
 * srážka, nepotvrzený termín), text neříká. Tvrzení, zařazení i nabídku časů má společné {@see OffersTwoSlots}.
 *
 * Když dva jiné časy nejsou (`AlternativeSlots` vrací 0–2), posílá myšlení {@see ApologyNoSlotsTemplate} (#231 část 4).
 */
final readonly class ApologyTwoSlotsTemplate extends MessageTemplate
{
    use OffersTwoSlots;

    public const string NAME = 'apology_two_slots';

    public function name(): string
    {
        return self::NAME;
    }

    private function opening(string $released, AssistantPersona $persona): string
    {
        return "Omlouvám se, termín {$released} nakonec nevyjde.";
    }
}
