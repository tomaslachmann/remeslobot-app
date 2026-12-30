<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\ClaimChecks\Facts\EarlierClaims;

/**
 * Tvrzení o záznamu, který svou zakázku zná (termín, faktura). Kontrola podle ní pozná, čeho se týkala dřívější zpráva
 * ({@see EarlierClaims}, #137). O dohodách zakázky nic neříká, to je až {@see AboutRecordedJob}.
 */
interface RecordOnJob extends SingleIdClaim
{
    /**
     * Zakázka záznamu, nebo `null`, když je bez zakázky. Čte ve firmě volajícího a najde i záznam, který už skončil.
     *
     * @param  array<string, mixed>  $claim  tvrzení v interním tvaru
     */
    public function jobId(array $claim): ?string;
}
