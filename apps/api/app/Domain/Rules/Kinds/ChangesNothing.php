<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\RuleInEffect;

/**
 * Druh, který pozná dohodu, jež by nic nezměnila, i když stejná na rozsahu neplatí (zrušení zákazu, který ve firmě
 * není; živé ověření 5. 12. 2026). Stejnou dohodu na rozsahu pozná `propose_rule` u každého druhu sám.
 */
interface ChangesNothing
{
    /**
     * Proč dohoda s parametry `$params` nic nezmění, jako část věty pro Báru, nebo `null`, když něco změní.
     * `$inEffect` jsou platné dohody tohoto druhu v celé firmě. TODO(#746): změna textu pro model bez evalu.
     *
     * @param  array<string, mixed>  $params
     * @param  list<RuleInEffect>  $inEffect
     */
    public function unchanged(array $params, array $inEffect): ?string;
}
