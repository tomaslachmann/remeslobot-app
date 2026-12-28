<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Rules\RuleTarget;

/**
 * Typ rozsahu, jehož entity mohou být to užší, čeho se úkon uvnitř svého cíle týká, když se neví čeho
 * ({@see Certainty::Within}; ADR 0051, invariant 2): zakázka u zprávy zákazníkovi bez určené zakázky.
 */
interface MayBeConcerned
{
    /**
     * Které z rozsahů tohoto typu `$scopeIds` (jen ty, na kterých platí nějaká dohoda) se mohou týkat cíle `$target`.
     * Jeden dotaz pro všechny, ve firmě z kontextu.
     *
     * @param  non-empty-list<string>  $scopeIds
     * @return list<string>
     */
    public function concerning(array $scopeIds, RuleTarget $target): array;
}
