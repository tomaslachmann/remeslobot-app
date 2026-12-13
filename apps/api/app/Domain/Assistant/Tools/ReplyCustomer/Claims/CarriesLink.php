<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;

/**
 * Druh tvrzení, jehož fráze je zástupné místo odkazu ve zprávě (odkaz na přijetí nabídky, #1965): odpověď s ním nese
 * odkaz ({@see MessageLinkRef}) a adresu složí až odeslání kanálem (`MessageLinks::expand()`). Model adresu nevidí ani
 * nepíše, dává jen tvrzení. Odpověď s takovým tvrzením se řemeslníkovi ohlásí ({@see notice()}). Nástroj se podle
 * druhu nevětví, ptá se jen na tuhle schopnost.
 */
interface CarriesLink extends ClaimKind
{
    /**
     * Odkaz, jehož zástupné místo je fráze tvrzení; `null`, když ho poslat nejde. Neptá se na režim „mluvím jen já“,
     * ten hlídá opora ({@see ClaimKind::support()}): odkaz potřebuje i karta, kterou řemeslník schvaluje. Běží v kontextu
     * firmy tahu.
     *
     * @param  array<string, mixed>  $claim
     */
    public function link(array $claim, ScriptContent $script): ?MessageLinkRef;

    /**
     * Co se řemeslník dozví, když odpověď s odkazem odejde; volá se jen u tvrzení, které odkaz má. Běží v kontextu
     * firmy tahu.
     *
     * @param  array<string, mixed>  $claim
     */
    public function notice(array $claim, ScriptContent $script): string;
}
