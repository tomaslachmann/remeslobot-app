<?php

namespace App\Domain\Drawer\Sections;

use App\Domain\Actions\Actor;
use App\Support\Registry\Named;

/**
 * Přihrádka šuplíku (CONTEXT: Přihrádka; vize 5.7, návrh 33): jedna z devíti pevných částí
 * šuplíku. Každá je modul ve vlastní podsložce a jméno je její stálé jméno v kontraktu; název
 * pro řemeslníka má aplikace. Pořadí neurčuje přihrádka, ale registr ({@see Sections}).
 *
 * Obsah přihrádky sem nepatří: aplikace ho čte z druhů záznamů (`Records`, #912).
 */
interface Section extends Named
{
    /**
     * Stálý údaj na dlaždici přihrádky (návrh 10b: jeden stálý údaj, ne výběr parťáka) pro aktéra,
     * ve firmě z `CompanyContext::run()` volajícího; `null`, dokud přihrádka údaj nemá (zakladatel
     * 9. 11. 2026: dlaždice bez obsahu je bez údaje).
     */
    public function count(Actor $actor): ?int;
}
