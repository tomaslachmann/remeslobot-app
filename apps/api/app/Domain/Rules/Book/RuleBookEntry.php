<?php

namespace App\Domain\Rules\Book;

use App\Domain\Rules\RuleOrigin;
use Carbon\CarbonImmutable;

/**
 * Jedna platná dohoda firmy, jak ji ukáže oddíl Dohody v Šuplíku ({@see RuleBook}, #262): věta, odkud je, pro koho
 * platí a od kdy, jestli ji vynucuje kód, nebo je to věta, kterou se Bára řídí. Vypínač ukončí verzi `$versionId`.
 */
final readonly class RuleBookEntry
{
    public function __construct(
        public string $ruleId,
        public string $versionId,
        public string $kind,
        public bool $enforced,
        public string $sentence,
        public RuleOrigin $origin,
        public string $scopeType,
        public string $scopeId,
        public string $scopeLabel,
        public CarbonImmutable $validFrom,
    ) {}
}
