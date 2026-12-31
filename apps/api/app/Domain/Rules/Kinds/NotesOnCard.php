<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeType;

/**
 * Druh, jehož dohoda může být platná, a přitom teď nic nezmění, protože řemeslník domluvil i něco jiného: karta návrhu to
 * řekne, ať nečeká, co nenastane (ADR 0051, scénář 36).
 */
interface NotesOnCard extends RuleKind
{
    /**
     * Věta pro řemeslníka za návrh dohody s parametry `$params` na rozsahu `$scope`, nebo `null`. `$then` jsou dohody, jak budou
     * platit po potvrzení. Ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $params
     */
    public function cardNote(array $params, ScopeType $scope, RulesInEffect $then): ?string;
}
