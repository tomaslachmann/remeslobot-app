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
        /** Krok o volání nic neřekl ({@see pass()}): v {@see and()} je neutrální prvek. */
        private bool $neutral = false,
    ) {}

    /**
     * Krok volání pustí dál a o výsledku nic neříká; rozhodnou ostatní kroky. Samotné (žádný krok
     * s názorem) znamená „proveď“ bez povolení, tedy nejpřísnější strop provedení.
     */
    public static function pass(): self
    {
        return new self(Verdict::Execute, null, false, neutral: true);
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
     * Přísnější z obou rozhodnutí. Krok bez názoru ({@see pass()}) výsledek nezmění, povolení
     * tedy ani neubere (review #375 S1). Při stejné přísnosti dvou kroků s názorem platí povolení,
     * jen když na něm stojí oba: krok, který povolení nedává, ho nepřidá (fail-closed; samostatnost
     * „proveď a oznam“ bez povolení ho nesmí nastavit, #345 z 3. 11.).
     */
    public function and(self $other): self
    {
        if ($other->neutral) {
            return $this;
        }
        if ($this->neutral) {
            return $other;
        }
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
