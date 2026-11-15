<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;

/**
 * Druh tvrzení, jehož opora platí jen v tahu, kde se to doopravdy stalo (třeba termín, který Bára v tomto tahu
 * potvrdila, #1083). Mimo takový tah tvrzení oporu nemá a dopadne jako každé bez opory. Rozhoduje modul druhu,
 * {@see ReplyClaims} se jen ptá, jestli to druh umí.
 */
interface RestsOnTurn
{
    /**
     * Stalo se v tahu `$turn` to, o co se tvrzení opírá? Volá se jen s tvrzením, kterému {@see ClaimKind::support()}
     * dalo oporu, v kontextu firmy tahu.
     *
     * @param  array<string, mixed>  $claim  tvrzení, jak ho poslal model
     */
    public function restsOn(array $claim, AssistantTurn $turn): bool;
}
