<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RulesServiceProvider;

/**
 * Co o úkonu říkají dohody jednoho druhu (ADR 0051). Modul v podsložce svého druhu (`Kinds/<Druh>`), registrovaný pod
 * {@see RulesServiceProvider::JUDGES}. Nese jen význam svého druhu: pro každý cíl úkonu řekne, co znamená jeho
 * nejkonkrétnější dohoda. Jak se hlasy skládají mezi cíli a druhy, říká {@see Authorization}; nový druh, který o úkonech
 * rozhoduje = nový modul a registrace.
 */
interface Judge
{
    /**
     * Co o úkonu říkají platné dohody tohoto druhu, nejvýš jedna pro každý cíl ({@see Ruling::$targets}); prázdné, když se
     * ho druh netýká nebo žádná dohoda neplatí. Dohody i cíle jsou připravené: soudce nic nenačítá.
     *
     * @return list<Reason>
     */
    public function judge(Ruling $ruling): array;
}
