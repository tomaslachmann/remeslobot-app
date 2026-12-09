<?php

namespace App\Domain\Assistant\Modes;

/**
 * Režim, ve kterém je ten, koho se Bára ptá, sám v rozhovoru (#1816, ADR 0049 zásada 8): otázka je součást její
 * odpovědi s možnostmi k ťuknutí (`ask_for_decision`, #1816), ne čekající karta. Nic na ní nevisí, takže nečeká a nemá
 * stav; další zprávou zmizí, jako otázka v Claude Code. Režim bez rozhraní (myšlení, kde v rozhovoru nikdo není)
 * se ptá kartou. Jádro ani nástroj se podle režimu nevětví, rozhoduje rozhraní.
 */
interface AsksInAnswer extends TurnMode {}
