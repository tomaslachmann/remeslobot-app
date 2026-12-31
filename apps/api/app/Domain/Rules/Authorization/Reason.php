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
        /** Úkon sama nepovolí ani nedrží, jen ruší zákaz méně přesné dohody („Novákovi piš“ proti „nikdy nezahajuj“). */
        public bool $lifts = false,
        /** Střetla se s dohodou, která říká něco jiného a není přesnější ani méně přesná: Bára se zeptá ({@see Precision}). */
        public bool $conflicts = false,
        /** Oblast, o které mluví i dohoda bez oblasti, když její druh o ničem jiném nemluví („nikdy sama nepiš“ jsou zprávy); `null`, když bez oblasti mluví o všem. */
        public ?string $speaksOnlyOf = null,
        /** O úkonu nemluví jistě (jen přes téma, které určil model), takže ho smí jen zpřísnit ({@see Precision}). */
        public bool $unsure = false,
    ) {}

    /** Pouští úkon: povoluje ho, nebo ruší zákaz. */
    public function allows(): bool
    {
        return $this->says === Execution::Allow || $this->lifts;
    }

    public function unsure(): self
    {
        return clone ($this, ['unsure' => true]);
    }

    public function overruled(): self
    {
        return clone ($this, ['overruled' => true, 'conflicts' => false]);
    }

    public function conflicting(): self
    {
        return clone ($this, ['overruled' => false, 'conflicts' => true]);
    }

    /** Co dohoda o provedení říká po složení: ve střetu se Bára zeptá; `null`, když o provedení nerozhoduje. */
    public function decides(): ?Execution
    {
        return match (true) {
            $this->overruled => null,
            $this->conflicts => Execution::RequireApproval,
            default => $this->says,
        };
    }
}
