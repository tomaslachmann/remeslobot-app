<?php

namespace App\Domain\Assistant;

use Carbon\CarbonImmutable;
use LogicException;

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
        /**
         * Poslední vstup ze zpráv subjektu, který tah vzal (včetně); `null` u tahu, který vstupy ze
         * zpráv nebere (tah z podnětů, #1093). Kde vstup ze zprávy být musí, čti {@see self::lastInput()}.
         */
        public ?string $lastInputId,
        /** Otisk promptu, instrukcí režimu a definic nástrojů, se kterými tah začal. */
        public string $agentVersion,
        public CarbonImmutable $startedAt,
        /** Podnět tahu (`assistant_turns.trigger`): určuje, odkud tah bere vstupy. */
        public string $trigger = 'message',
    ) {}

    /**
     * Poslední vstup ze zpráv, na který tah odpovídá. Jen pro tah, který vstupy ze zpráv bere
     * (odpověď zákazníkovi, navazující tah, hledání v šuplíku); u tahu bez nich je to chyba programu.
     */
    public function lastInput(): string
    {
        return $this->lastInputId ?? throw new LogicException("Tah {$this->id} ({$this->trigger}) nebere vstupy ze zpráv.");
    }

    /** Tentýž tah s jiným subjektem: rozhovor se mezitím přesunul a předání k němu patří tam. */
    public function movedTo(string $subjectId): self
    {
        return new self($this->id, $this->companyId, $this->mode, $this->subjectType, $subjectId, $this->afterInputId, $this->lastInputId, $this->agentVersion, $this->startedAt, $this->trigger);
    }
}
