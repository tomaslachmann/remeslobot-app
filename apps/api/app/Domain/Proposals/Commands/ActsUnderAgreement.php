<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Allowances\CardConcern;
use App\Domain\Proposals\Proposal;
use App\Domain\Rules\Authorization\Act;

/**
 * Odložený příkaz, který o svých úkonech pod dohodami ví víc, než říkají akce z {@see GrantedByAgreement} a
 * {@see OffersAutonomy}: zpráva zákazníkovi není akce a uvolnění termínu po lhůtě volbu „příště se neptat“ běžně nemá.
 * Karta z nich pozná, jestli se Bára ptá kvůli střetu dvou dohod a jestli by ho volba na kartě vyřešila ({@see CardConcern::acts()}, #2537).
 */
interface ActsUnderAgreement extends DeferredCommand
{
    /**
     * Tytéž úkony, o jakých dohody rozhodly, než karta vznikla, bez souhlasu, který by dalo její schválení; `null`, když by
     * teď odejít nesměly ani po schválení, nebo se o nich dohody neptají.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @return list<Act>|null
     */
    public function acts(array $input, Proposal $proposal): ?array;
}
