<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Script\ScriptContent;

/**
 * Druh tvrzení, který Báře u některých případů bez opory poradí, co říct místo toho. Rada má přednost
 * před {@see ClaimKind::endsTurnWithoutSupport()}: Bára dostane další pokus s tímhle sdělením.
 */
interface GuidesRetry
{
    /**
     * Co má Bára říct místo tvrzení bez opory; `null` = tenhle případ rada nemá. Běží v kontextu firmy tahu.
     *
     * @param  array<string, mixed>  $claim  tvrzení, kterému {@see ClaimKind::support()} oporu nedalo
     */
    public function retryAdvice(array $claim, ScriptContent $script): ?string;
}
