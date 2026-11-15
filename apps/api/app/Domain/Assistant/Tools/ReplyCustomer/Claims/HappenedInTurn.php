<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Draft\ReplyDraft;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;

/**
 * Druh tvrzení, jehož opora platí jen tehdy, když se **konkrétní věc**, o kterou se opírá, stala v tomto tahu (třeba
 * termín, který Bára v tomto tahu potvrdila, #1083). Mimo takový tah tvrzení oporu nemá a dopadne jako každé bez opory.
 * Rozhoduje modul druhu, {@see ReplyClaims} se jen ptá, jestli to druh umí; opora tak platí stejně pro bránu i nástroj.
 *
 * Neplést s klíčem `rests_on` v opoře tvrzení ({@see ReplyDraft}, #745): ten říká jen **druh podkladu** kontroly
 * (třeba slova řemeslníka), který tah musí dostat, a konkrétní věc nerozliší. Druh, který potřebuje konkrétní věc
 * z tahu, patří sem. Jméno je jiné úmyslně, aby si oba mechanismy nikdo nespletl (review #1089, kolo 2 L5).
 */
interface HappenedInTurn
{
    /**
     * Stalo se v tahu `$turn` to, o co se tvrzení opírá? Volá se jen s tvrzením, kterému {@see ClaimKind::support()}
     * dalo oporu, v kontextu firmy tahu.
     *
     * @param  array<string, mixed>  $claim  tvrzení, jak ho poslal model
     */
    public function happenedIn(array $claim, AssistantTurn $turn): bool;
}
