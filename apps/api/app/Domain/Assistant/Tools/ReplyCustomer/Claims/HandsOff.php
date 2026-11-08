<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

/**
 * Druh tvrzení, se kterým Bára věc nechává na řemeslníkovi (CONTEXT: Předání): řemeslník dostane
 * otázku, co zákazník chce. Když je to v odpovědi jediné tvrzení, zákazník dostane jen šablonu předání;
 * vedle jiných tvrzení odpověď normálně pokračuje a otázka vznikne vedle ní.
 * Nástroj ani brána se neptají, o který druh jde, jen jestli tohle umí.
 */
interface HandsOff
{
    /**
     * O čem má řemeslník rozhodnout: pole, která dostane otázka předání. Volá se jen s tvrzením,
     * kterému {@see ClaimKind::support()} dalo oporu.
     *
     * @param  array<string, mixed>  $claim  tvrzení, jak ho poslal model
     * @return array<string, mixed>
     */
    public function topic(array $claim): array;
}
