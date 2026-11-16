<?php

namespace App\Domain\Ai\Spending;

use App\Support\Time\LocalDate;
use RuntimeException;

/**
 * Útratu nejde převést na koruny: do daného dne není uložený žádný kurz ČNB. Chyba provozu
 * (stažení kurzu neproběhlo), ne tichý pevný kurz (rozhodnutí zakladatele 16. 11. 2026, #1117).
 */
final class ExchangeRateMissing extends RuntimeException
{
    public static function on(LocalDate $day): self
    {
        return new self("Chybí kurz USD z ČNB pro den {$day} i pro dny před ním.");
    }
}
