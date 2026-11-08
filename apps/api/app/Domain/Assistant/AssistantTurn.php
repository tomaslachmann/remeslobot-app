<?php

namespace App\Domain\Assistant;

use Carbon\CarbonImmutable;

/**
 * Tah parťáka (CONTEXT: Tah), jak ho vidí moduly režimu, subjektu a nástrojů: kdo, v jakém
 * režimu, nad čím a které vstupy subjektu vzal. Kroky a stav vede jádro tahu.
 */
final readonly class AssistantTurn
{
    public function __construct(
        public string $id,
        public string $companyId,
        public AssistantMode $mode,
        public string $subjectType,
        public string $subjectId,
        /** Vstupy subjektu po této pozici (výlučně); `null` = od začátku. */
        public ?string $afterInputId,
        /** Poslední vstup, který tah vzal (včetně). */
        public string $lastInputId,
        /** Otisk promptu, instrukcí režimu a definic nástrojů, se kterými tah začal. */
        public string $agentVersion,
        public CarbonImmutable $startedAt,
        /** Podnět tahu (`assistant_turns.trigger`): určuje, odkud tah bere vstupy. */
        public string $trigger = 'message',
    ) {}

    /** Tentýž tah s jiným subjektem: rozhovor se mezitím přesunul a předání k němu patří tam. */
    public function movedTo(string $subjectId): self
    {
        return new self($this->id, $this->companyId, $this->mode, $this->subjectType, $subjectId, $this->afterInputId, $this->lastInputId, $this->agentVersion, $this->startedAt, $this->trigger);
    }
}
