<?php

namespace App\Domain\Proposals\Withdrawals;

use App\Domain\Proposals\Proposal;
use App\Support\Registry\Named;

/**
 * Druh důvodu, proč byla čekající karta stažená, který Bára má mít v rozhovoru (#2055, ADR 0049 zásady 4 a 10): fakt
 * výsledku karty vedle `result`. Důvod uloží stažení ({@see Proposal::$withdrawal}), jádro modul jen najde podle
 * uloženého jména ({@see WithdrawalReasons}) a podle druhu se nevětví. Nový druh = nový modul a registrace.
 */
interface WithdrawalReason extends Named
{
    /**
     * Fakta výsledku stažené karty `$card` pro model (data, ne věta za řemeslníka), z uložených faktů `$facts`.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function facts(Proposal $card, array $facts): array;
}
