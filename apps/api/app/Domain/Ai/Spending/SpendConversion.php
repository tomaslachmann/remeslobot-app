<?php

namespace App\Domain\Ai\Spending;

use App\Support\Time\LocalDate;

/**
 * Převod útraty za model (mikro-USD, `company_spend_days`) na koruny pro stropy útraty (návrh §1.6,
 * #1117). Bere denní kurz ČNB platný pro den útraty; den bez kurzu (víkend, svátek, výpadek
 * stažení) nahradí posledním známým kurzem před ním. Jen čtení z databáze, žádné volání ven.
 *
 * Pro dnešek (do vyhlášení lístku po 14:30) a pro dny bez lístku je výsledek předběžný: po stažení
 * lístku toho dne se změní. Volající ho proto neukládá jako konečný.
 */
interface SpendConversion
{
    /**
     * Útrata dne firmy v haléřích, zaokrouhlená na celý haléř polovinou nahoru.
     *
     * Výjimka je chyba provozu, ne stav firmy: volající jí nesmí shodit tah zákazníka ani jinou
     * práci, která na převodu nezávisí. Alarm provozovateli už odešel (nejvýš jednou za hodinu a den).
     *
     * @throws ExchangeRateMissing žádný kurz do toho dne neznáme
     */
    public function hellers(int $microUsd, LocalDate $day): int;
}
