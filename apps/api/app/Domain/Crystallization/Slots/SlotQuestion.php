<?php

namespace App\Domain\Crystallization\Slots;

use App\Domain\Crystallization\Delta\SlotEntry;

/**
 * Otázka ke slotu: z nejasnosti od modelu, nebo z pravidla nad hodnotou modulu druhu věty.
 * Slot s otázkou je nejasný; po domluvení se z ní stane otázka řemeslníkovi.
 */
final readonly class SlotQuestion implements SlotEntry
{
    /** @param  list<SlotValue>  $options  možnosti, ze kterých řemeslník vybírá */
    public function __construct(
        public string $slot,
        public string $text,
        public array $options = [],
    ) {}

    public function withSlot(string $slot): static
    {
        return new self($slot, $this->text, $this->options);
    }

    /** @param  list<SlotValue>  $options */
    public function withOptions(array $options): self
    {
        return new self($this->slot, $this->text, $options);
    }

    /**
     * Otázka jako data: pro uložení bloku, pro model i pro telefon. Možnosti jsou hodnoty slotu,
     * jak je vrátil model (`SlotValue::$data`).
     *
     * @return array{slot: string, question: string, options: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['slot' => $this->slot, 'question' => $this->text, 'options' => array_map(fn (SlotValue $option) => $option->data, $this->options)];
    }

    /** @param  array{slot: string, question: string, options: list<array<string, mixed>>}  $data  z {@see toArray()} */
    public static function fromArray(array $data): self
    {
        return new self($data['slot'], $data['question'], array_map(fn (array $option) => new SlotValue($option), $data['options']));
    }
}
