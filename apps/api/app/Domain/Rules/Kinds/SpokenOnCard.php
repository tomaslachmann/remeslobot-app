<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Company\Persona\TradesmanAddress;

/**
 * Druh, který na kartě s víc dohodami najednou umí místo kanonické věty říct, co se po potvrzení bude dít. Zapíše se
 * dál kanonická věta; druh bez téhle schopnosti ji i ukáže.
 */
interface SpokenOnCard extends RuleKind
{
    /**
     * Věta karty pro dohodu s parametry `$params`, nebo `null`, když stačí kanonická. `$card` jsou všechny dohody karty:
     * věta se smí odkázat jen na to, co karta říká. Ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $params
     * @param  list<array{kind: string, params: array<string, mixed>}>  $card
     */
    public function spoken(array $params, array $card, TradesmanAddress $address): ?string;
}
