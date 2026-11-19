<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Modes\TurnMode;

/**
 * Nástroj, kterým si Bára v tahu vede poznámky bez dopadu ven (zápis poptávky, #1197). Dnes ho má jen režim
 * zákazník; strana firmy přijde s částí 2, až bude mít zápis jak přečíst.
 *
 * Strop volání (#1189): provedené volání se nepočítá do rady ({@see TurnMode::toolCallAdvice()}), stejně jako
 * odpověď. Rada měří kroky k vyřízení věci a poznámka žádný takový krok není; v prototypu #1196 zápis tahy
 * zákazníka na radu tlačil. Do tvrdé pojistky ({@see TurnMode::toolCallLimit()}) se počítá, ať se tah zápisem
 * nezacyklí. U zákazníka je pojistka 20 a jen hlídá cyklus. V režimu bez rady je pojistka zároveň pracovní
 * rozpočet (Hlídač 4, řemeslník 8), takže poznámka by tam rozpočet ubírala. Proto režimy bez rady poznámky
 * zatím nemají a rozhodnutí pro ně patří k části 2.
 *
 * Píše se až po ostatních nástrojích tahu. Když po ní přijde další provedený krok, výsledky nástrojů to Báře
 * řeknou a ona posoudí, jestli zápis přepsat. Pozná se to z pořadí kroků, ne z textu.
 */
interface NotesTool extends TurnTool {}
