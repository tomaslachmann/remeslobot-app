<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Slots\SlotValue;

/** Položka `changes` z okna: nová hodnota slotu, nebo jeho smazání. */
final readonly class SlotChange implements SlotEntry
{
    private function __construct(public string $slot, public ?SlotValue $value) {}

    public static function set(string $slot, SlotValue $value): self
    {
        return new self($slot, $value);
    }

    /** Smazání (druh hodnoty, který bere každý slot): slot se vyprázdní. */
    public static function clear(string $slot): self
    {
        return new self($slot, null);
    }

    /** Nová hodnota, nebo smazání, když hodnota je `null`. */
    public static function of(string $slot, ?SlotValue $value): self
    {
        return new self($slot, $value);
    }

    public function withSlot(string $slot): static
    {
        return new self($slot, $this->value);
    }
}
