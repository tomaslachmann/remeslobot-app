<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;

/**
 * Druh tvrzení o záznamu zákazníka (nabídka, doklad, termín), který umí říct, jestli zákazník tenhle údaj už dostal,
 * nebo je domluvený (#1990). Zakladatel 13. 12. 2026 ke známým údajům: „Zopakuje sama (Doporučeno)“: co zákazník už
 * dostal nebo co je potvrzené, smí Bára zopakovat vždy, bez karty; dohody dál řídí jen nové věci (nový čas, nová cena,
 * sleva). Známý údaj proto o odpovědi nerozhoduje: {@see ReplyClaims::decision()} se na třídu rizika druhu u něj neptá.
 * Jedna definice pro všechny druhy; co je u záznamu „už sděleno“, ví jen modul druhu, jádro se podle druhu nevětví.
 */
interface KnownToCustomer
{
    /**
     * Dostal zákazník údaj z tohoto tvrzení už dřív, nebo je domluvený? Volá se jen s tvrzením, kterému
     * {@see ClaimKind::support()} dalo oporu, v kontextu firmy. Když to nejde poznat, `false`: o odpovědi pak rozhodne
     * třída rizika druhu jako u nového údaje.
     *
     * @param  array<string, mixed>  $claim  tvrzení v interním tvaru
     * @param  array<string, mixed>  $support  opora z {@see ClaimKind::support()}
     */
    public function known(array $claim, array $support): bool;
}
