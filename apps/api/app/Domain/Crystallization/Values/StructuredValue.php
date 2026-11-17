<?php

namespace App\Domain\Crystallization\Values;

use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Společný základ druhů hodnot, které slot drží tak, jak je model vrátil. Stabilizátor hodnotu
 * nečte; rozumí jí jen pravidla a převod na návrh v modulu druhu věty.
 */
abstract readonly class StructuredValue implements ValueKind
{
    public function valid(array $data): bool
    {
        foreach ($this->nonEmpty() as $field) {
            $value = $data[$field] ?? null;

            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    public function value(array $data): SlotValue
    {
        return new SlotValue($data);
    }

    public function fitsEverySlot(): bool
    {
        return false;
    }

    public function reference(array $data): ?Reference
    {
        $field = $this->referenceField();
        $id = $field === null ? null : $data[$field] ?? null;

        return is_string($id) ? new Reference($this->name(), $id) : null;
    }

    public function rowName(array $data): ?string
    {
        $field = $this->rowNameField();
        $name = $field === null ? null : $data[$field] ?? null;

        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    /** Pole s tím, jak řemeslník řekl, co řádek pojmenuje; `null` = řádek nepojmenuje. */
    protected function rowNameField(): ?string
    {
        return null;
    }

    /** Pole s id z kontextu firmy, na které hodnota odkazuje (druh odkazu je jméno druhu hodnoty); `null` = neodkazuje. */
    protected function referenceField(): ?string
    {
        return null;
    }

    /**
     * Textová pole, která nesmí být prázdná (id, jak to řemeslník řekl).
     *
     * @return list<string>
     */
    protected function nonEmpty(): array
    {
        return [];
    }
}
