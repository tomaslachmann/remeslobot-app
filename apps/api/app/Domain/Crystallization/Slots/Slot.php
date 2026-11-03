<?php

namespace App\Domain\Crystallization\Slots;

use App\Domain\Crystallization\Rows\RowSlot;

/**
 * Jedno pole bloku: hodnota, stav, u nejasného slotu otázka a u opravy předchozí hodnota
 * (`CONTEXT.md`). Neměnný; přechody vracejí nový slot.
 */
final readonly class Slot
{
    /**
     * @param  string  $key  klíč slotu (`kdo`, slot v řádku `rows[r1].mnozstvi` podle {@see RowSlot}…)
     * @param  string|null  $frozenAfter  `segment_id` posledního segmentu, který model viděl, když slot ztuhl
     */
    private function __construct(
        public string $key,
        public SlotState $state,
        public ?SlotValue $value = null,
        public ?SlotQuestion $question = null,
        public ?SlotValue $previousValue = null,
        public ?string $frozenAfter = null,
    ) {}

    public static function empty(string $key): self
    {
        return new self($key, SlotState::Empty);
    }

    /** Nová hodnota ze změny; `null` slot vyprázdní. */
    public function changed(?SlotValue $value): self
    {
        return new self($this->key, $value === null ? SlotState::Empty : SlotState::Candidate, $value);
    }

    /** Hodnota z ověřené opravy: nese předchozí hodnotu, aby ji UI ukázalo. */
    public function corrected(?SlotValue $value): self
    {
        $changed = $this->changed($value);

        return new self($changed->key, $changed->state, $changed->value, previousValue: $this->value);
    }

    public function unclear(SlotQuestion $question): self
    {
        return new self($this->key, SlotState::Unclear, $this->value, $question, $this->previousValue);
    }

    public function frozen(string $afterSegment): self
    {
        return new self($this->key, SlotState::Frozen, $this->value, null, $this->previousValue, $afterSegment);
    }

    /** Ťuknutí řemeslníka: hodnota zůstává a kód ji už nezmění. */
    public function locked(): self
    {
        return new self($this->key, SlotState::Locked, $this->value, $this->question, $this->previousValue, $this->frozenAfter);
    }

    /** Ztuhne jen kandidát (ten má vždy hodnotu); prázdný slot nemá co držet. */
    public function canFreeze(): bool
    {
        return $this->state === SlotState::Candidate;
    }
}
