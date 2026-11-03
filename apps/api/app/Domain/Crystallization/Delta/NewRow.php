<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Položka `novy_radek` z okna: nový řádek bloku s hodnotami jeho polí. `row_id` mu přidělí
 * kód a od dalšího okna ho model vrací beze změny (návrh §3.2, M2).
 */
final readonly class NewRow
{
    /** @param  array<string, SlotValue>  $values  hodnoty podle pole řádku (`mnozstvi`, `polozka`…) */
    public function __construct(public array $values) {}
}
