<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use InvalidArgumentException;

/**
 * Stav slotů bloku, který při diktátu vzniká živě (`CONTEXT.md`), a jeho řádky. Neměnný;
 * slot, který blok nezná, je prázdný. Řádky mají stabilní `row_id`, který přiděluje kód
 * a model ho od dalšího okna jen vrací (ADR 0042, M2); řádek se nikdy neodebere.
 */
final readonly class Block
{
    /** @var array<string, Slot> */
    private array $slots;

    /**
     * @param  list<Slot>  $slots
     * @param  list<string>  $rows  `row_id` řádků v pořadí, v jakém vznikly
     */
    public function __construct(array $slots = [], private array $rows = [])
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
        return new self(array_values([...$this->slots, $slot->key => $slot]), $this->rows);
    }

    /** Řemeslník ťukl na slot: kód ho od teď nezmění. */
    public function lock(string $key): self
    {
        return $this->with($this->slot($key)->locked());
    }

    /** @return list<string> `row_id` řádků v pořadí, v jakém vznikly */
    public function rows(): array
    {
        return $this->rows;
    }

    /** `row_id`, který dostane příští nový řádek; řádky se neodebírají, takže se neopakuje. */
    public function nextRowId(): string
    {
        return 'r'.(count($this->rows) + 1);
    }

    public function withRow(string $rowId): self
    {
        if (in_array($rowId, $this->rows, true)) {
            throw new InvalidArgumentException("Řádek {$rowId} v bloku už je.");
        }

        return new self($this->slots(), [...$this->rows, $rowId]);
    }

    /** Patří slot bloku? Slot mimo řádky ano, slot v řádku jen tehdy, když blok řádek zná. */
    public function canHold(string $key): bool
    {
        $rowId = RowSlot::rowId($key);

        return $rowId === null || in_array($rowId, $this->rows, true);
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
