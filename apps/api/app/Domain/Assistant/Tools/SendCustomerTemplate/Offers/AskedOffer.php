<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\RoomMessage;

/**
 * Nabídka šablony o záznamu, na jehož zastavenou zprávu se Bára řemeslníka může ptát (vrácená změna, ADR 0050: storno
 * platby faktury #2479, zahozená úprava nabídky #2522). Jádro nástroje se podle záznamu nevětví, jen se zeptá, jestli ji
 * nabídka má, jako u {@see LinkedOffer} a {@see HeldOffer}. Šablona má jediné tvrzení, druh záznamu je jeho druh.
 */
interface AskedOffer extends TemplateOffer
{
    /**
     * Otázka, která u řemeslníka čeká a rozhoduje o zprávě k témuž záznamu z `$ids`, nebo `null`. Dokud čeká, myšlení novou
     * zprávu nezačne; kartu, která už vznikla, řemeslník schválit smí. Čte ve firmě volajícího.
     *
     * @param  array<string, string>  $ids
     */
    public function waitingQuestion(array $ids): ?Proposal;

    /**
     * ID záznamu, o kterém je odeslaná zpráva `$message`, když po ní čekající karta s touhle šablonou k témuž záznamu nemusí
     * platit; jinak `null`. Jestli opravdu neplatí, rozhodne stejné pravidlo jako při schválení. Čte ve firmě volajícího.
     */
    public function sentAbout(RoomMessage $message): ?string;
}
