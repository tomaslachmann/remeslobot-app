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
}
