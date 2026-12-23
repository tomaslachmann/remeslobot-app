<?php

namespace App\Domain\Appointments\Releases;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;

/**
 * Zpráva po uvolnění termínu, který zákazník do lhůty nepotvrdil, a dva jiné volné časy ({@see OffersTwoSlots}, #231;
 * zakladatel 23. 12. 2026: „Ano, Bára mu napíše a nabídne jiný čas (Doporučeno)“). Na rozdíl od
 * {@see ApologyTwoSlotsTemplate} se neomlouvá: termín skončil, protože chybělo potvrzení zákazníka.
 *
 * TODO(#746): eval znění.
 */
final readonly class UnconfirmedTwoSlotsTemplate extends MessageTemplate
{
    use OffersTwoSlots;

    public const string NAME = 'unconfirmed_two_slots';

    public function name(): string
    {
        return self::NAME;
    }

    private function opening(string $released, AssistantPersona $persona): string
    {
        return "Termín {$released} jsem ".$persona->gender->pick('uvolnila', 'uvolnil').', protože mi včas nepřišlo vaše potvrzení.';
    }
}
