<?php

namespace App\Domain\Assistant\Tools;

/**
 * Nástroj, po kterém Bára říká částku, kterou spočítal kód (součet záznamů `get_total`, kalkulačka `calculate`, #923, #1890).
 * Tah, který takový nástroj úspěšně zavolal, nepouští odpověď proudem, nenese přemýšlení a jde přes kontrolu částek;
 * jádro režimu se podle nástroje nevětví (`TotalsCheck`).
 * Nový takový nástroj je implementace tohoto rozhraní.
 */
interface SumsMoney extends TurnTool {}
