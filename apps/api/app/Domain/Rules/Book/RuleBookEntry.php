<?php

namespace App\Domain\Rules\Book;

use App\Domain\Rules\RuleInEffect;

/**
 * Jedna platná dohoda firmy, jak ji ukáže oddíl Dohody v Šuplíku ({@see RuleBook}, #262): dohoda s větou, původem,
 * rozsahem a začátkem platnosti, k tomu popisek rozsahu pro člověka a jestli ji vynucuje kód, nebo je to věta, kterou
 * se Bára řídí. Vypínač ukončí verzi `$rule->versionId`.
 */
final readonly class RuleBookEntry
{
    public function __construct(
        public RuleInEffect $rule,
        public bool $enforced,
        public string $scopeLabel,
    ) {}
}
