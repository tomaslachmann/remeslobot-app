<?php

namespace App\Domain\Crystallization\Values;

use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Společný základ druhů hodnot, které slot drží tak, jak je model vrátil. Stabilizátor hodnotu
 * nečte; rozumí jí jen pravidla a převod na návrh v modulu druhu věty.
 */
abstract readonly class StructuredValue implements ValueKind
{
    public function value(array $data): SlotValue
    {
        return new SlotValue($data);
    }
}
