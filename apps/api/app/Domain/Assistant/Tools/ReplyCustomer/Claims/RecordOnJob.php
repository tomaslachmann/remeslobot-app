<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

/**
 * Tvrzení o záznamu, který svou zakázku zná (termín, nabídka, faktura). Kontrola podle ní pozná, čeho se týkala dřívější zpráva
 * ({@see EarlierClaims}, #137). O dohodách zakázky nic neříká, to je až {@see AboutRecordedJob}.
 */
interface RecordOnJob extends SingleIdClaim
{
    /**
     * Zakázky záznamů `$ids` jedním dotazem, podle id záznamu; záznam bez zakázky nebo neznámý chybí. Čte ve firmě
     * volajícího a najde i záznam, který už skončil.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function jobIds(array $ids): array;
}
