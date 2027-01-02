<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rules\RulesInEffect;

/**
 * Druh, který na kartě s víc dohodami umí místo kanonické věty říct, co se po potvrzení bude dít. Zapíše se
 * dál kanonická věta; druh bez téhle schopnosti ji i ukáže.
 */
interface SpokenOnCard extends RuleKind
{
    /**
     * Věta karty pro dohodu s parametry `$params`, nebo `null`, když stačí kanonická. `$card` jsou všechny dohody karty:
     * věta se smí odkázat jen na to, co karta říká. `$then` je výsledný stav: co podle něj Bára neudělá, věta neslíbí.
     * Ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $params
     * @param  list<array{kind: string, params: array<string, mixed>}>  $card
     */
    public function spoken(array $params, array $card, RulesInEffect $then, TradesmanAddress $address): ?string;
}
