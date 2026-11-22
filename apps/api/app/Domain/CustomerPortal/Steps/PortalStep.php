<?php

namespace App\Domain\CustomerPortal\Steps;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLink;
use App\Support\Registry\Named;

/**
 * Krok zákazníka ze stránky portálu (#35, #274): modul pro každý krok, registrovaný v {@see PortalSteps}
 * pod jménem, které nese skryté pole formuláře. Krok sám najde, čeho se týká (`subject` ze vstupu), a to
 * jen u zakázky odkazu; pak volá existující akci svého modulu. Jádro portálu se podle kroku nevětví.
 */
interface PortalStep extends Named
{
    /**
     * Provede krok jako aktér z odkazu. Zakázka je vždy zakázka odkazu, nikdy ze vstupu. `null` = krok
     * u tohoto předmětu není (nepatří k zakázce odkazu, nebo ho stránka nenabízí); stránka pak odpoví
     * jako u neplatného odkazu.
     */
    public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result;
}
