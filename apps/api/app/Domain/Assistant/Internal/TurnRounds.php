<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Role;
use App\Domain\Assistant\Modes\TurnMode;

/**
 * Pojistka kol tahu (#1274, varianta B z #1272; obdoba volitelné pojistky kol v Agent SDK): kolik kol modelu tahu
 * smí smyčka ({@see TurnLoop}) udělat, ve všech režimech stejně. Je to záchrana proti zacyklení, ne rozpočet:
 * peníze tahu hlídá strop útraty tahu (`TurnBudget`, #1273), opakované volání detekce opakování (#1275). Model ji
 * neslyší. Počet volání režimy neomezují (`toolCallLimit()` zmizel, #1274 část b); jak tah na pojistce skončí, říká
 * režim ({@see TurnMode::atRoundGuard()}).
 *
 * Kolo je jedna odpověď modelu tahu a v rozhovoru tahu je každá zprávou asistenta: jiné zprávy asistenta
 * kontext tahu nemá (historie je ve vrstvě 6 jako text). Proto se kola počítají z rozhovoru, který se má poslat:
 * obnovený tah ho skládá ze záznamu volání modelu ({@see TurnRestore}), takže po pádu počítá dál, ne od nuly.
 * Vynucená odpověď po konci tahu ({@see TurnAnswer}) je jedno volání navíc a pojistka ji nezastaví.
 *
 * Výše: porada firmy v živém ověření #1260 udělala v průměru 2,5 volání, Hlídač nad zakázkou 1–2. Pojistka stojí
 * vysoko nad běžným provozem (ticket #1274: „kolem 25“).
 */
final class TurnRounds
{
    public const int LIMIT = 25;

    /** Došla pojistka, kdyby se poslal rozhovor `$next`? Ano, když v něm je už {@see self::LIMIT} odpovědí modelu. */
    public static function reached(Prompt $next): bool
    {
        return count(array_filter($next->messages, fn (Message $message) => $message->role === Role::Assistant)) >= self::LIMIT;
    }
}
