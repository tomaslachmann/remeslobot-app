<?php

namespace App\Domain\Crystallization\Slots;

/**
 * Otázka ke slotu: z nejasnosti od modelu, nebo z pravidla nad hodnotou modulu druhu věty.
 * Slot s otázkou je nejasný; po domluvení se z ní stane otázka řemeslníkovi.
 */
final readonly class SlotQuestion
{
    /** @param  list<SlotValue>  $options  možnosti, ze kterých řemeslník vybírá */
    public function __construct(
        public string $slot,
        public string $text,
        public array $options = [],
    ) {}

    /** Táž otázka pod jiným klíčem slotu (jádro přeloží `tmp_id` nového řádku na `row_id`). */
    public function withSlot(string $slot): static
    {
        return new self($slot, $this->text, $this->options);
    }
}
