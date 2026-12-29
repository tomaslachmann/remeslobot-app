<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RuleInEffect;

/** Střet dohody, kterou řemeslník teprve potvrzuje, s dohodou, která už platí ({@see Crossings::of()}). */
final readonly class Crossing
{
    public function __construct(
        /** Platná dohoda, se kterou se nová kříží. */
        public RuleInEffect $with,
        /** Která z těch dvou úkon povoluje: nová, nebo platná? Ta dostane přednost, když řemeslník řekne „jednej sama“. */
        public bool $newAllows,
    ) {}
}
