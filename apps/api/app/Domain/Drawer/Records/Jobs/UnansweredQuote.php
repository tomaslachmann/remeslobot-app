<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Nabídka bez odpovědi (#949, návrh 11c „nabídka 22. 10. · bez odpovědi“): zakázka je nabídnutá
 * a zákazník od té doby 14 dní nenapsal (zakladatel 10. 11. 2026). Odpověď zákazníka je
 * jakákoli příchozí zpráva v jeho místnosti po nabídce, i od kontaktní osoby; obsah se nečte
 * (ADR 0041). Řádek takové zakázky aplikace ztlumí.
 */
final class UnansweredQuote
{
    /** Kolik dní bez odpovědi stačí ke ztlumení; dny firmy v jejím pásmu. */
    public const int DAYS = 14;

    /** Je nabídka zakázky s těmito fakty k `$now` bez odpovědi? */
    public static function muted(JobFacts $facts, CarbonImmutable $now, Timezone $timezone): bool
    {
        return $facts->quotedAt !== null
            && ! $facts->answeredAfterQuote
            && $facts->quotedAt->setTimezone($timezone->name)->addDays(self::DAYS) <= $now;
    }
}
