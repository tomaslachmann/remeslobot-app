<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use Carbon\CarbonImmutable;

/**
 * Druh tvrzení, který zákazníkovi nabízí konkrétní začátky časů k výběru (#1815, ADR 0049 zásada 8): výloha je ukáže
 * jako tlačítka. Modul druhu řekne, které časy tvrzení nabízí; čtečka ({@see ClaimKind} podle registru) se jen ptá,
 * jestli to druh umí. Nic se neparsuje z textu, časy jsou ze strukturovaného tvrzení.
 */
interface OffersTimes
{
    /**
     * Začátky nabízených časů; prázdné, když tvrzení žádný konkrétní čas nenabízí (celé okno) nebo je neplatné. Výjimku
     * nevyhazuje, protože id okna nebo času se čte přes `fromId`/`instant`, které při neznámém, cizím nebo poškozeném
     * id vrátí null, a takové tvrzení se přeskočí. Běží v kontextu firmy zprávy.
     *
     * @param  array<string, mixed>  $claim  tvrzení, jak ho poslal model
     * @return list<CarbonImmutable>
     */
    public function offeredStarts(array $claim): array;
}
