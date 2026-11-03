<?php

namespace App\Domain\Crystallization\Slots;

/**
 * Strukturovaná hodnota slotu, jak ji vrátil model (osoba, položka, číslo, jednotka, cena,
 * čas…). Stabilizátor ji nečte: jen ji drží a předá pravidlům modulu druhu věty, který jí rozumí.
 */
final readonly class SlotValue
{
    /** @param  array<string, mixed>  $data */
    public function __construct(public array $data) {}
}
