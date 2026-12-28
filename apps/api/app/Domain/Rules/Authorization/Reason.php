<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RuleInEffect;

/**
 * Dohoda, která se s úkonem potkala ({@see Decision::$reasons}): co o něm říká a komu z dotčených lidí patří. Karta
 * a odmítnutí z nich berou „proč“ a jmenují všechny (ADR 0051, scénář 12).
 */
final readonly class Reason
{
    public function __construct(
        /** Co o provedení úkonu tahle dohoda říká; `null`, když o provedení nemluví (dohoda o komunikaci). */
        public ?Execution $says,
        /** Dohoda s kanonickou větou, ze které karta a odmítnutí berou „proč“. */
        public RuleInEffect $rule,
        /** Člověk úkonu, pro kterého dohoda mluví; `null` u úkonu bez člověka. */
        public ?string $personId,
        /** O úkonu mluví, ale nerozhodla: přebila ji konkrétnější dohoda téhož druhu, nebo přesnější dohoda jiného ({@see Precision}; ADR 0051, invariant 6). */
        public bool $overruled = false,
        /**
         * Dohoda platí jen u jedné z možných zakázek zákazníka a neví se, které se úkon týká ({@see Act::$scopeCertain};
         * ADR 0051, invariant 2).
         */
        public bool $scopeUncertain = false,
    ) {}

    /** Táž dohoda, kterou přebila přesnější ({@see self::$overruled}). */
    public function overruled(): self
    {
        return new self($this->says, $this->rule, $this->personId, true, $this->scopeUncertain);
    }
}
