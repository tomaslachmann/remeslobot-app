<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;

/**
 * Druh tvrzení, který u napsané zprávy umí říct, proč jeho údaj mezitím ztratil oporu: starší karta při schválení
 * ({@see ReplyClaims::refusal()}) i nedoručená zpráva posílaná znovu ({@see ReplyClaims::lostSupport()}). Jádro se podle
 * druhu nevětví, důvod zná jen modul druhu.
 *
 * Rozhraní zároveň rozhoduje: nedoručená zpráva s tvrzením takového druhu se bez opory znovu nepošle. Ostatní druhy ji nedrží.
 */
interface ExplainsLostSupport extends ClaimKind
{
    /**
     * Důvod jednou větou pro Báru, která ho řekne řemeslníkovi; `null`, když druh o důvodu nic neví. Běží v kontextu firmy.
     *
     * @param  array<string, mixed>  $claim  tvrzení v interním tvaru
     */
    public function lostSupport(array $claim, ScriptContent $script): ?string;
}
