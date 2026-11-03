<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Slots\SlotValue;

/** Položka `zmeny` z okna: nová hodnota slotu, nebo jeho smazání. */
final readonly class SlotChange implements SlotEntry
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

    public function withSlot(string $slot): static
    {
        return new self($slot, $this->value);
    }
}
