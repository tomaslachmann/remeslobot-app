<?php

namespace App\Domain\Proposals;

use Closure;

/**
 * Zpráva řemeslníkovi, která jen informuje (oznámení), jedna na klíč: kdo ji zakládá z jiné domény, jde přes tenhle
 * port a druh návrhu nezná. Opakované volání se stejným klíčem druhou zprávu nezaloží.
 */
interface TradesmanNotices
{
    /**
     * Položí zprávu nad subjektem `$subjectType`/`$subjectId` pod klíčem `$key`, pokud tam ještě není. Text
     * dodá `$text` až potom; `null` = zpráva nevznikne.
     *
     * @param  Closure(): ?string  $text
     */
    public function raise(string $companyId, string $subjectType, string $subjectId, string $key, Closure $text): void;
}
