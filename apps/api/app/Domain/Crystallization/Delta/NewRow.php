<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Položka `novy_radek` z okna: nový řádek bloku s hodnotami jeho polí. `row_id` mu přidělí
 * jádro a od dalšího okna ho model vrací beze změny (návrh §3.2, M2). Ve stejném okně na
 * řádek odkazuje přes `tmp_id` od modelu klíčem {@see RowSlot::newRowKey()}.
 */
final readonly class NewRow
{
    /**
     * @param  string  $tmpId  `tmp_id` od modelu, platí jen v tomto okně
     * @param  array<string, SlotValue>  $values  hodnoty podle pole řádku (`mnozstvi`, `polozka`…)
     */
    public function __construct(public string $tmpId, public array $values = []) {}
}
