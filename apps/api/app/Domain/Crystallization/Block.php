<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;

/**
 * Stav slotů bloku, který při diktátu vzniká živě (`CONTEXT.md`). Neměnný; slot, který
 * blok nezná, je prázdný.
 */
final readonly class Block
{
    /** @var array<string, Slot> */
    private array $slots;

    /** @param  list<Slot>  $slots */
    public function __construct(array $slots = [])
    {
        $indexed = [];

        foreach ($slots as $slot) {
            $indexed[$slot->key] = $slot;
        }

        $this->slots = $indexed;
    }

    public function slot(string $key): Slot
    {
        return $this->slots[$key] ?? Slot::empty($key);
    }

    /** @return list<Slot> */
    public function slots(): array
    {
        return array_values($this->slots);
    }

    public function with(Slot $slot): self
    {
        return new self(array_values([...$this->slots, $slot->key => $slot]));
    }

    /** Řemeslník ťukl na slot: kód ho od teď nezmění. */
    public function lock(string $key): self
    {
        return $this->with($this->slot($key)->locked());
    }

    /**
     * Otázky nejasných slotů, jedna na slot; po domluvení se z nich stanou otázky řemeslníkovi.
     *
     * @return list<SlotQuestion>
     */
    public function questions(): array
    {
        $questions = [];

        foreach ($this->slots as $slot) {
            if ($slot->state === SlotState::Unclear && $slot->question !== null) {
                $questions[] = $slot->question;
            }
        }

        return $questions;
    }
}
