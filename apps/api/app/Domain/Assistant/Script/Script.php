<?php

namespace App\Domain\Assistant\Script;

use Carbon\CarbonImmutable;

/**
 * Scénář (CONTEXT: Scénář): co parťák smí zákazníkovi sám říct a udělat. Výstup je text vrstvy 4
 * kontextu (návrh §1.2) a zároveň podklad, proti kterému se ověří tvrzení odpovědi (§2.2).
 */
interface Script
{
    /**
     * @param  string|null  $personId  člověk subjektu; `null` u místnosti bez člověka
     * @param  string  $channel  kanál, kterým tah odpovídá (jméno z registru kanálů)
     */
    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent;

    /**
     * Scénář pro chvíli, kdy řemeslník schvaluje odpověď z karty. Jako {@see for()}, ale čas, který Bára
     * už nabídla, platí, dokud je volný a jde ho podržet, i když mezitím vypadl z prvních časů (posunula
     * se lhůta, uvolnil se dřívější den).
     */
    public function forApproval(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent;
}
