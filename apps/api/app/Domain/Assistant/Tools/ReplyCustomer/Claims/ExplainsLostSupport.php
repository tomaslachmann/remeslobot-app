<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;

/**
 * Druh tvrzení, který u napsané zprávy umí říct, proč jeho údaj mezitím ztratil oporu: starší karta při schválení
 * ({@see ReplyClaims::refusal()}) i nedoručená zpráva posílaná znovu ({@see ReplyClaims::lostSupport()}). Jádro se podle
 * druhu nevětví, důvod zná jen modul druhu.
 *
 * Rozhraní zároveň rozhoduje: zpráva s tvrzením takového druhu bez opory neodejde z fronty ani se nedoručená nepošle znovu.
 * Ostatní druhy ji nedrží. Že z fronty neodešla, řekne řemeslníkovi modul druhu ({@see LostSupportRecheck}).
 */
interface ExplainsLostSupport extends ClaimKind
{
    /**
     * Údaje, které text s tvrzením říká, z opory `$support` ({@see ClaimKind::support()}). Uloží se k tvrzení na kartě
     * i u zprávy ({@see ReplyClaims::STATED}), aby se před odesláním porovnaly s dnešními, ne hledaly v textu.
     *
     * @param  array<string, mixed>  $support
     * @return array<string, mixed>
     */
    public function stated(array $support): array;

    /**
     * Platí údaje `$stated`, které text říká, i podle dnešní opory `$support`?
     *
     * @param  array<array-key, mixed>  $stated
     * @param  array<string, mixed>  $support
     */
    public function stillStated(array $stated, array $support): bool;

    /**
     * Důvod jednou větou pro Báru, která ho řekne řemeslníkovi; `null`, když druh o důvodu nic neví. Běží v kontextu firmy.
     *
     * @param  array<string, mixed>  $claim  tvrzení v interním tvaru
     */
    public function lostSupport(array $claim, ScriptContent $script): ?string;
}
