<?php

namespace App\Domain\Assistant\Modes\Customer\Channels;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\Named;

/**
 * Pokyny kanálu odpovědi v režimu zákazník (#1036): jak se má odpověď psát, když jde zákazníkovi tímto kanálem
 * (prostý text, délka). Modul v podsložce `Channels/<Kanál>` s vlastním `instructions.md`, registrovaný pod
 * {@see AssistantServiceProvider::CUSTOMER_CHANNEL_INSTRUCTIONS}; jméno modulu je jméno kanálu z registru kanálů
 * místností (`sms`). Kanál bez modulu (výloha, e-mail, sdílení) žádné pokyny nedostane. Nástroje, scénář ani
 * kontroly kanál nemění: jsou společné celému režimu.
 */
interface ChannelInstructions extends Named
{
    /** Krátký blok pokynů pro model, stejný pro všechny firmy. */
    public function instructions(): string;
}
