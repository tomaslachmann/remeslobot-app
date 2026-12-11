<?php

namespace App\Domain\Jobs;

/**
 * Důvod (CONTEXT: Důvod), proč byla zakázka ztracena nebo zrušena: kategorie z pevného
 * seznamu. Volná poznámka je `jobs.close_note`, do události nepatří (ADR 0040).
 *
 * `created_by_mistake`: zakázka založená omylem se nemaže, uzavře se s tímhle důvodem, nepočítá se do ztracených
 * a v Šuplíku se schová (zakladatel 25. 11. 2026, #1574).
 */
enum CloseReason: string
{
    case CustomerRejected = 'customer_rejected';
    case CustomerUnresponsive = 'customer_unresponsive';
    case Price = 'price';
    case CustomerCancelled = 'customer_cancelled';
    case CompanyCancelled = 'company_cancelled';
    case Other = 'other';
    case CreatedByMistake = 'created_by_mistake';
}
