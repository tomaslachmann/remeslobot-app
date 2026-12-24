<?php

namespace App\Domain\Rules;

use App\Domain\People\Person;

/**
 * Co má řemeslník s Bárou domluvené o jejích odpovědích zákazníkům (#1446), pro bránu tahu a odchozí zprávy. Čte se
 * z dohod ({@see RulesInEffect}) ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
interface ReplyAgreements
{
    /**
     * Dohoda, podle které chce řemeslník odpověď zákazníkovi `$customer` nejdřív vidět, nebo `null`, když odchází rovnou.
     * Bez zákazníka (místnost bez člověka) rozhodne dohoda pro celou firmu.
     */
    public function shownFirst(?Person $customer): ?RuleInEffect;
}
