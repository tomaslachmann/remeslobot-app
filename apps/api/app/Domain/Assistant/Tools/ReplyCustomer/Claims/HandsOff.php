<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Tools\TurnQuestion;

/**
 * Druh tvrzení, se kterým Bára věc nechává na řemeslníkovi (CONTEXT: Předání): řemeslník dostane
 * otázku, co zákazník chce, pokud mu nestačí ta, kterou tah už položil ({@see questionSuffices()}). Když je to
 * v odpovědi jediné tvrzení, zákazník dostane jen šablonu předání; vedle jiných tvrzení odpověď normálně pokračuje.
 * Nástroj ani brána se neptají, o který druh jde, jen jestli tohle umí.
 */
interface HandsOff
{
    /**
     * O čem má řemeslník rozhodnout: pole, která dostane otázka předání. Volá se jen s tvrzením,
     * kterému {@see ClaimKind::support()} dalo oporu.
     *
     * @param  array<string, mixed>  $claim  tvrzení, jak ho poslal model
     * @param  array<string, mixed>  $support  opora z {@see ClaimKind::support()}: co druh ověřil nad daty firmy
     * @return array<string, mixed>
     */
    public function topic(array $claim, array $support): array;

    /**
     * Platí tvrzení v tahu z tohoto zdroje? `false` = oporu nemá: řemeslník nic nedostane a tvrzení dopadne
     * jako každé bez opory, Báře poradí {@see GuidesRetry}.
     */
    public function appliesIn(TurnSource $source): bool;

    /**
     * Stačí u tohoto tvrzení řemeslníkovi otázka, kterou mu tah už položil ({@see TurnQuestion::askedIn()})?
     * Pak další karta nevznikne a zákazník šablonu dostane dál.
     *
     * @param  array<string, mixed>  $claim  tvrzení, kterému {@see ClaimKind::support()} dalo oporu
     */
    public function questionSuffices(array $claim): bool;

    /**
     * Dostane zákazník u tohoto tvrzení jen šablonu předání, i když je v odpovědi ještě něco jiného (#64: u reklamace
     * Bára vinu nepřizná ani neodmítne)? Text Báry pak nikam nejde a kontrolu neprochází.
     *
     * @param  array<string, mixed>  $claim  tvrzení, kterému {@see ClaimKind::support()} dalo oporu
     */
    public function withholdsReply(array $claim): bool;
}
