<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\Verdict;

/**
 * Co jeden krok brány řekne o volání ({@see GateStep}): rozhodnutí, důvod pro model a jestli
 * rozhodnutí stojí na povolení oblasti od řemeslníka (pro strop verdiktu, #344).
 */
final readonly class StepVerdict
{
    private function __construct(
        public Verdict $verdict,
        public ?string $reason,
        public bool $granted,
    ) {}

    /** Krok volání pustí dál; o výsledku rozhodnou ostatní. */
    public static function pass(): self
    {
        return new self(Verdict::Execute, null, false);
    }

    /** Krok volání odmítne; `$reason` je instruktivní text pro model. */
    public static function reject(string $reason): self
    {
        return new self(Verdict::Reject, $reason, false);
    }

    /** Rozhodnutí třídy rizika s výslovným příznakem povolení ({@see RiskDecision::$granted}). */
    public static function of(RiskDecision $decision): self
    {
        return new self($decision->verdict, $decision->reason, $decision->granted);
    }

    /**
     * Přísnější z obou rozhodnutí. Při stejné přísnosti platí povolení, jen když stojí na povolení
     * obě: krok, který povolení nezná, ho nepřidá.
     */
    public function and(self $other): self
    {
        if ($this->verdict->severity() !== $other->verdict->severity()) {
            return $other->verdict->severity() > $this->verdict->severity() ? $other : $this;
        }

        return new self($this->verdict, $other->reason ?? $this->reason, $this->granted && $other->granted);
    }

    /** Odmítnutí: další kroky se už neptají. */
    public function rejects(): bool
    {
        return $this->verdict === Verdict::Reject;
    }
}
