<?php

namespace App\Domain\Ai\Spending;

use App\Support\Time\LocalDate;

/**
 * Převod útraty za model (mikro-USD, `company_spend_days`) na koruny pro stropy útraty (návrh §1.6,
 * #1117). Bere denní kurz ČNB platný pro den útraty; den bez kurzu (víkend, svátek, výpadek
 * stažení) nahradí posledním známým kurzem před ním. Jen čtení z databáze, žádné volání ven.
 */
interface SpendConversion
{
    /**
     * Útrata dne firmy v haléřích, zaokrouhlená na celý haléř.
     *
     * @throws ExchangeRateMissing žádný kurz do toho dne neznáme; provozovatel dostal alarm
     */
    public function halers(int $microUsd, LocalDate $day): int;
}
