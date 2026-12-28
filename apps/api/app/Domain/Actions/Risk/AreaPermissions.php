<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Target;

/**
 * Povolení po oblastech: smí parťák akci tohoto typu provést sám? Odpověď dají dohody o samostatnosti
 * (#1446, implementace v modulu dohod); bez dohody se parťák zeptá.
 *
 * Povolení má rozsah jako režim „auto“ proti „ručně schválit“ (zakladatel 3. 11. 2026: „může to
 * uživatel povolit třeba jen pro určitého zákazníka nebo může pro všechno nebo nemusí vůbec“):
 * žádný, jeden zákazník, nebo všichni.
 */
interface AreaPermissions
{
    /**
     * @param  class-string  $type  typ akce (nebo čtecího nástroje), o kterém brána rozhoduje
     * @param  list<Target>  $targets  entity, kterých se akce týká; povolení jen pro ně platí jen u nich.
     *                                 Prázdné = akce bez entity, platí jen povolení pro všechny.
     * @param  Effect  $effect  změní akce jen stav ve firmě, nebo z ní odejde zpráva ven
     */
    public function granted(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): bool;
}
