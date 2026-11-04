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
}
