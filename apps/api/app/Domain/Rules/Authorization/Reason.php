<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleTarget;

/** Dohoda, která se s úkonem potkala ({@see Decision::$reasons}): co o něm říká a pro který jeho cíl. */
final readonly class Reason
{
    public function __construct(
        /** Co o provedení úkonu tahle dohoda říká; `null`, když o provedení nemluví (dohoda o komunikaci). */
        public ?Execution $says,
        /** Dohoda s kanonickou větou, ze které karta a odmítnutí berou „proč“. */
        public RuleInEffect $rule,
        /** Cíl úkonu, pro který dohoda mluví; u možného cíle ({@see RuleTarget::$possible}) se neví, jestli se ho úkon týká. */
        public RuleTarget $target,
        /** Jak se má řemeslník o úkonu dozvědět; `null`, když o tom dohoda nemluví. */
        public ?Inform $inform = null,
        /** O úkonu mluví, ale nerozhodla: přebila ji přesnější dohoda, nebo ji člen pro tenhle úkon pustil ({@see Authorization}). */
        public bool $overruled = false,
    ) {}

    public function overruled(): self
    {
        return new self($this->says, $this->rule, $this->target, $this->inform, true);
    }
}
