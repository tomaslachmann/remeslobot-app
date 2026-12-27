<?php

namespace App\Domain\Quotes;

use App\Domain\Actions\Rejection;
use Illuminate\Support\Facades\Log;

/**
 * Odmítnutí zápisu nabídky nebo slevy, ke kterému vede jen chyba v kódu (obsah karty nebo klíče řádků, které neprošly
 * kontrolou): řemeslník dostane jednu větu bez interních pojmů a technický důvod jde jen do logu (zakladatel
 * 27. 12. 2026: „Nahradit“). Obecné řešení pro všechny příkazy je #2544.
 */
final class QuoteNotSaved
{
    public const string SAID = 'Nabídku se nepodařilo uložit. Zkus to prosím znovu.';

    /** Odmítnutí s kódem `$code`; `$technical` je důvod pro vývojáře, bez osobních údajů. */
    public static function because(string $code, string $technical): Rejection
    {
        Log::warning('Nabídku se nepodařilo uložit.', ['code' => $code, 'reason' => $technical]);

        return new Rejection($code, self::SAID);
    }
}
