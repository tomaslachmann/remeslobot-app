<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RuleInEffect;

/** Dohoda, která o úkonu rozhodla ({@see Decision::$reasons}): co říká a komu z dotčených lidí patří. */
final readonly class Reason
{
    public function __construct(
        /** Co o provedení úkonu tahle dohoda říká; `null`, když o provedení nemluví (dohoda o komunikaci). */
        public ?Execution $says,
        /** Dohoda s kanonickou větou, ze které karta a odmítnutí berou „proč“. */
        public RuleInEffect $rule,
        /** Člověk úkonu, pro kterého dohoda rozhodla; `null` u úkonu bez člověka. */
        public ?string $personId,
    ) {}
}
