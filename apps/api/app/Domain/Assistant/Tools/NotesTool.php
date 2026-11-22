<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Modes\TurnMode;

/**
 * Nástroj, kterým si Bára v tahu vede poznámky bez dopadu ven (zápis poptávky, #1197): zákazník a telefon
 * `update_enquiry_brief`, řemeslník a Hlídač `update_job_brief`.
 *
 * Rada k počtu volání (#1189, rozhodnutí orchestrátora 19. 11. 2026, ADR 0041 upřesnění #1197): provedená poznámka
 * se do rady ({@see TurnMode::toolCallAdvice()}) nepočítá v žádném režimu. Rada měří kroky k vyřízení věci a poznámka
 * žádný takový krok není. Proti zacyklení poznámky hlídá stejná pojistka kol jádra jako všechno ostatní (`TurnRounds`,
 * #1274): vlastní strop poznámek zmizel spolu se stropem volání režimu.
 *
 * Píše se až po ostatních nástrojích tahu. Když po ní přijde další provedený krok, výsledky nástrojů to Báře
 * řeknou a ona posoudí, jestli zápis přepsat. Pozná se to z pořadí kroků, ne z textu.
 */
interface NotesTool extends TurnTool {}
