<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Result;

/**
 * Příkaz, jehož karta upozorňuje na něco, co provedení nebrání, ale řemeslník to má vědět (u faktury chybějící zápis
 * v rejstříku). Na kartě to vidí sám; když ji vyřídí dohoda, neviděl ji, a věta souhlasu mu to proto řekne (zakladatel
 * 23. 12. 2026: „Vystaví sama a upozornění řekne (Doporučeno)“).
 */
interface ReportsUnseen extends ReportsOutcome
{
    /** Doplněk za {@see ReportsOutcome::outcomeNote()} z výsledku úspěšného provedení, ne ze snímku karty; ve firmě z kontextu; `null`, když není na co upozornit. */
    public function unseenNote(Result $result): ?string;
}
