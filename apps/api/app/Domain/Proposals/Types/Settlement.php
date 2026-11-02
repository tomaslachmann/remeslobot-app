<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Result;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Steps\StepKind;

/**
 * Jak návrh dopadl podle rozhodnutí a co z něj exekutor provede. Výsledek i krok do deníku
 * plynou z toho, jak dopadl příkaz, ne z druhu návrhu: provedený příkaz je „udělal“,
 * odmítnutý příkaz „zahodil“ a výsledek `failed`; zamítnutí i stažení „zahodil“. Odpověď
 * bez příkazu (otázka, oznámení) je čin řemeslníka, ne parťáka, a krok nemá.
 */
final readonly class Settlement
{
    public function __construct(
        public SettlementOutcome $outcome,
        public ?CommandCall $command = null,
    ) {}

    public static function withdrawn(): self
    {
        return new self(SettlementOutcome::Withdrawn);
    }

    public function outcome(?Result $command): SettlementOutcome
    {
        return $command === null || $command->ok() ? $this->outcome : SettlementOutcome::Failed;
    }

    public function stepKind(?Result $command): ?StepKind
    {
        if ($command !== null) {
            return $command->ok() ? StepKind::Did : StepKind::Discarded;
        }

        return in_array($this->outcome, [SettlementOutcome::Declined, SettlementOutcome::Withdrawn], true) ? StepKind::Discarded : null;
    }
}
