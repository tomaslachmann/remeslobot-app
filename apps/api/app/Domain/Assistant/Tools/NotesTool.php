<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Modes\TurnMode;

/**
 * Nástroj, kterým si Bára v tahu vede poznámky bez dopadu ven (zápis poptávky, #1197). Provedené volání
 * se nepočítá do rady volání ({@see TurnMode::toolCallAdvice()}), stejně jako odpověď: poznámka není krok
 * k vyřízení věci, jen zápis toho, co se zjistilo. Do tvrdé pojistky ({@see TurnMode::toolCallLimit()})
 * se počítá, ať se tah nezacyklí. Píše se až po ostatních nástrojích tahu: když po ní přijde další provedený
 * krok, výsledky nástrojů to Báře řeknou, než odpoví. Pozná se z pořadí kroků, ne z textu.
 */
interface NotesTool extends TurnTool {}
