<?php

namespace App\Domain\Drawer\Sections\Agreements;

use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;

/**
 * Pevné hranice v oddílu Dohody (návrh 33b: „Tyhle nejdou vypnout“): co Bára nikdy neudělá sama, ať se s ní
 * řemeslník domluví na čemkoli. Jsou to stálé kódy v pevném pořadí; větu pro řemeslníka k nim má aplikace. Hranice
 * tu nic nevynucuje, drží je moduly, kterým patří (brána akcí, odchozí zprávy); číslo ve větě (`per_day` u stropu
 * zahajovaných zpráv) se čte od vlastníka.
 */
final class FixedBoundaries
{
    /**
     * @return list<array{code: string, per_day?: int}>
     */
    public static function all(): array
    {
        return [
            ['code' => 'money_never_alone'],
            ['code' => 'says_it_is_ai'],
            // TODO(#260): hodiny okna zpráv ponese dohoda `initiation_window` (oddíl Pravidla), až bude na main.
            ['code' => 'quiet_hours'],
            ['code' => 'initiated_daily_limit', 'per_day' => InitiatedLimit::PER_DAY],
            ['code' => 'no_discount_cancel_document'],
        ];
    }
}
