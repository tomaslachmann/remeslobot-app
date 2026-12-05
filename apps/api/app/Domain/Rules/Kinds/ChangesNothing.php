<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Scopes\ScopeType;

/**
 * Druh, který pozná dohodu, jež by nic nezměnila, i když stejná na rozsahu neplatí (zrušení zákazu, který pro ten
 * rozsah neplatí; živé ověření 5. 12. 2026). Stejnou dohodu na rozsahu pozná `propose_rule` u každého druhu sám.
 */
interface ChangesNothing
{
    /**
     * Proč dohoda s parametry `$params` na rozsahu konkrétnosti `$specificity` ({@see ScopeType::specificity()}) nic
     * nezmění, jako část věty pro Báru, nebo `null`, když něco změní. `$agreements` jsou platné dohody tohoto druhu
     * v celé firmě i ty, které čekají na kartě. TODO(#746): změna textu pro model bez evalu.
     *
     * @param  array<string, mixed>  $params
     * @param  list<array{params: array<array-key, mixed>, specificity: int}>  $agreements
     */
    public function unchanged(array $params, int $specificity, array $agreements): ?string;
}
