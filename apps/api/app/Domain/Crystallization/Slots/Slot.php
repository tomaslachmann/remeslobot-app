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

    /**
     * Slot jako data: pro uložení bloku mezi okny, pro model i pro telefon.
     *
     * @return array{slot: string, state: string, value: array<string, mixed>|null, question: array{slot: string, question: string, options: list<array<string, mixed>>}|null, previous_value: array<string, mixed>|null, frozen_after: string|null}
     */
    public function toArray(): array
    {
        return [
            'slot' => $this->key,
            'state' => $this->state->value,
            'value' => $this->value?->data,
            'question' => $this->question?->toArray(),
            'previous_value' => $this->previousValue?->data,
            'frozen_after' => $this->frozenAfter,
        ];
    }

    /**
     * Slot uložený {@see toArray()}; stav i předchozí hodnotu bere, jak byly.
     *
     * @param  array{slot: string, state: string, value: array<string, mixed>|null, question: array{slot: string, question: string, options: list<array<string, mixed>>}|null, previous_value: array<string, mixed>|null, frozen_after: string|null}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['slot'],
            SlotState::from($data['state']),
            $data['value'] === null ? null : new SlotValue($data['value']),
            $data['question'] === null ? null : SlotQuestion::fromArray($data['question']),
            $data['previous_value'] === null ? null : new SlotValue($data['previous_value']),
            $data['frozen_after'],
        );
    }

    /** Ztuhne jen kandidát (ten má vždy hodnotu); prázdný slot nemá co držet. */
    public function canFreeze(): bool
    {
        return $this->state === SlotState::Candidate;
    }
}
