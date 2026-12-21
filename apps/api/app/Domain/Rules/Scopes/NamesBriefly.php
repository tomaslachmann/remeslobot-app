<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Rules\RuleInEffect;

/**
 * Typ rozsahu, jehož popisek pro kartu ({@see ScopeType::label()}) nese víc, než je potřeba tam, kde se opakuje u každé
 * oblasti přehledu samostatnosti (`only_for`, {@see RuleInEffect::onlyFor()}): člověk má na kartě i kontakt, v přehledu
 * stačí jméno (review #2148 kolo 2, L1). Typ bez značky má popisek krátký sám (role, skupina, firma).
 */
interface NamesBriefly
{
    /** Krátký popisek rozsahu s uloženým `scope_id` ve firmě z kontextu. */
    public function briefLabel(string $scopeId): string;
}
