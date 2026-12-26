<?php

namespace App\Domain\People\Erasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Actions\Rejection;
use App\Domain\People\Actions\EraseLateWrites;

/**
 * Krok výmazu ({@see ErasureStep}) nad tím, co zapisují tahy Báry: tah, který při výmazu běžel, dopíše svůj výsledek až po
 * něm (#1569). Pouští ho {@see EraseLateWrites} po potvrzeném výmazu, i opakovaně.
 */
interface ErasesLateWrites
{
    /**
     * Smaže, co o lidech `$personIds` zapsaly tahy z období `$started`. Tah patří do období podle svého ID (uuid7).
     *
     * @param  non-empty-list<string>  $personIds
     *
     * @throws Rejection
     */
    public function eraseLate(ActionContext $context, array $personIds, InvocationPeriod $started): void;
}
