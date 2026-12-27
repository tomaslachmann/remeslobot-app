<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RulesServiceProvider;

/**
 * Co o úkonu říkají dohody jednoho druhu (ADR 0051). Modul v podsložce svého druhu (`Kinds/<Druh>`), registrovaný pod
 * {@see RulesServiceProvider::JUDGES}; {@see Authorization} se podle druhu nevětví, jen složí, co moduly řeknou.
 * Nový druh, který o úkonech rozhoduje = nový modul a registrace.
 */
interface Judge
{
    /**
     * Co o úkonu `$act` říká platná dohoda tohoto druhu, nebo `null`, když se ho druh netýká nebo žádná dohoda neplatí.
     * Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
     */
    public function judge(Act $act): ?Judgement;
}
