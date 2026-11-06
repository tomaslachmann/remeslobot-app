<?php

namespace App\Domain\Assistant\Context;

use Carbon\CarbonImmutable;

/**
 * Scénář (CONTEXT: Scénář): co parťák smí zákazníkovi sám říct a udělat, jako text vrstvy 4
 * kontextu (návrh §1.2). Odkazovatelné podklady nesou stabilní identifikátory.
 */
interface Script
{
    /**
     * @param  string|null  $personId  člověk subjektu; `null` u místnosti bez člověka
     * @param  string  $channel  kanál, kterým tah odpovídá
     */
    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): string;
}
