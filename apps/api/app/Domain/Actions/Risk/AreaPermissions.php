<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Actor;

/**
 * Povolení po oblastech: smí parťák akci tohoto typu provést sám? Odpověď dají samostatnost
 * (#58, `autonomy_settings` pro druh práce a rozsah) a dohody řemeslníka (#194). Dokud nejsou,
 * je vázané „bez povolení“, takže se parťák vždy zeptá.
 *
 * Povolení má rozsah jako režim „auto“ proti „ručně schválit“ (zakladatel 3. 11. 2026: „může to
 * uživatel povolit třeba jen pro určitého zákazníka nebo může pro všechno nebo nemusí vůbec“):
 * žádný, jeden zákazník, nebo všichni.
 */
interface AreaPermissions
{
    /**
     * @param  class-string  $type  typ akce (nebo čtecího nástroje), o kterém brána rozhoduje
     * @param  string|null  $personId  zákazník, kterého se akce týká; povolení jen pro něj platí
     *                                 jen u něj. `null` = akce bez zákazníka, platí jen povolení
     *                                 pro všechny.
     */
    public function granted(Actor $actor, string $type, ?string $personId): bool;
}
