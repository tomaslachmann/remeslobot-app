<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;

/**
 * Kanál, který se kontroly ptá ještě na něco vedle nálezů (#2064 D2): totéž volání modelu odpoví ano/ne navíc a volající
 * to dostane ve verdiktu ({@see Verdict::$answers}). O tom, jestli text smí odejít, otázka nerozhoduje. Kanál bez tohoto
 * rozhraní pošle kontrole přesně to co dřív.
 */
interface AsksCheck
{
    /**
     * Otázky pro kontrolu: jméno pole odpovědi a popis, kdy je odpověď `true` ({@see ClaimCheck::verdict()}).
     *
     * @return array<string, string>
     */
    public function questions(): array;
}
