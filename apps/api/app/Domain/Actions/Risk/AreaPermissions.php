<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Actor;

/**
 * Povolení po oblastech: smí parťák akci tohoto typu provést sám? Odpověď dají samostatnost
 * (#58, `autonomy_settings` pro druh práce a rozsah) a privilegia uživatele (#194). Dokud nejsou,
 * je vázané „bez povolení“, takže se parťák vždy zeptá.
 */
interface AreaPermissions
{
    /**
     * @param  class-string  $type  typ akce (nebo čtecího nástroje), o kterém brána rozhoduje
     */
    public function granted(Actor $actor, string $type): bool;
}
