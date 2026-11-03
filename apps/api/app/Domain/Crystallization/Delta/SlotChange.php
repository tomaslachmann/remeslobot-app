<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Slots\SlotValue;

/** Položka `zmeny` z okna: nová hodnota slotu, nebo jeho smazání. */
final readonly class SlotChange
{
    private function __construct(public string $slot, public ?SlotValue $value) {}

    public static function set(string $slot, SlotValue $value): self
    {
        return new self($slot, $value);
    }

    /** `{ druh: 'smazat' }`: slot se vyprázdní. */
    public static function clear(string $slot): self
    {
        return new self($slot, null);
    }

    /** Táž změna pod jiným klíčem slotu (jádro přeloží `tmp_id` nového řádku na `row_id`). */
    public function withSlot(string $slot): static
    {
        return new self($slot, $this->value);
    }
}
