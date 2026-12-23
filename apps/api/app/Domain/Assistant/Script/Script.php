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
     *
     * Volné časy počítá i s cestou řemeslníka, volá tedy síť a nepatří do transakce.
     */
    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent;

    /**
     * Scénář, proti kterému se ověří tvrzení odpovědi: jako {@see for()}, ale volné časy nevybírá (`slots` je prázdné)
     * a síť nevolá. Čas, který Bára nabízí, najde podle jeho `id` a platí, dokud je volný a jde ho podržet.
     */
    public function forClaims(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent;

    /**
     * Scénář pro chvíli, kdy řemeslník schvaluje odpověď z karty: jako {@see forClaims()}, takže čas platí, i když
     * mezitím vypadl z prvních časů (posunula se lhůta, uvolnil se dřívější den).
     */
    public function forApproval(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent;
}
