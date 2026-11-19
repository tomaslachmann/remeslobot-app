<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Modes\TurnMode;

/**
 * Nástroj, kterým si Bára v tahu vede poznámky bez dopadu ven (zápis poptávky, #1197): zákazník a telefon
 * `update_enquiry_brief`, řemeslník a Hlídač `update_job_brief`.
 *
 * Strop volání (#1189, rozhodnutí orchestrátora 19. 11. 2026, ADR 0041 upřesnění #1197): provedená poznámka
 * se nepočítá do pracovního rozpočtu tahu v žádném režimu, ani do rady ({@see TurnMode::toolCallAdvice()}),
 * ani do stropu ({@see TurnMode::toolCallLimit()}). Rada i strop měří kroky k vyřízení věci a poznámka žádný
 * takový krok není; v režimech bez rady (Hlídač 4, řemeslník 8) je strop zároveň pracovní rozpočet a poznámka by
 * ho ubírala. Proti zacyklení mají poznámky vlastní pojistku se stejným stropem jako režim: další poznámku nad
 * něj brána odmítne a odmítnuté volání se do stropu počítá, takže tah vždy skončí. Nejhorší případ je tak 2L
 * volání tahu při stropu režimu L: u zákazníka 40, u řemeslníka 16, u Hlídače 8 (review #1234 L3).
 *
 * Píše se až po ostatních nástrojích tahu. Když po ní přijde další provedený krok, výsledky nástrojů to Báře
 * řeknou a ona posoudí, jestli zápis přepsat. Pozná se to z pořadí kroků, ne z textu.
 */
interface NotesTool extends TurnTool {}
