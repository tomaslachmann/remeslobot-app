<?php

namespace App\Domain\Drawer\Sections\Agreements;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\QuietHours;
use LogicException;

/**
 * Pevné hranice v oddílu Dohody (návrh 33b: „Tyhle nejdou vypnout“): co Bára nikdy neudělá sama, ať se s ní
 * řemeslník domluví na čemkoli. Jsou to stálé kódy v pevném pořadí; větu pro řemeslníka k nim má aplikace. Hranice
 * tu nic nevynucuje, drží je moduly, kterým patří (brána akcí, odchozí zprávy), a každé číslo ve větě se čte od
 * vlastníka: strop zahajovaných zpráv (`per_day`) i hodiny noční zdi (`from`, `until`), aplikace si je nedomýšlí.
 *
 * `quiet_hours` je jen zeď, kterou žádné nastavení nepřebije ({@see QuietHours::wall()}). Okno zahajovaných zpráv
 * firmy (výchozí Po–Pá 8–18) pevné není, řemeslník ho mění; jestli ho má oddíl taky ukázat, čeká na zakladatele
 * (otázka v #295).
 */
final class FixedBoundaries
{
    /**
     * @return list<array{code: string, per_day?: int, from?: string, until?: string}>
     */
    public static function of(Company $company): array
    {
        // Zeď je každý den stejná: jeden úsek, kdy psát smí; mlčí se od jeho konce do jeho začátku.
        [$opens, $closes] = QuietHours::wall($company)->toArray()[1][0] ?? throw new LogicException('Noční zeď nemá hodiny.');

        return [
            ['code' => 'money_never_alone'],
            ['code' => 'says_it_is_ai'],
            ['code' => 'quiet_hours', 'from' => $closes, 'until' => $opens],
            ['code' => 'initiated_daily_limit', 'per_day' => InitiatedLimit::PER_DAY],
            ['code' => 'no_discount_cancel_document'],
        ];
    }
}
