<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotValue;
use InvalidArgumentException;

/**
 * Položka `new_rows` z okna: nový řádek bloku s hodnotami jeho polí. `row_id` mu přidělí
 * jádro a od dalšího okna ho model vrací beze změny (návrh §3.2, M2). Ve stejném okně na
 * řádek odkazuje přes `tmp_id` od modelu klíčem {@see RowSlot::newRowKey()}. Prázdný `tmp_id`
 * nevznikne: poškozený klíč nového řádku má prázdný `tmp_id` a nesmí se na žádný řádek přeložit.
 * Nový řádek bez `tmp_id` z výstupu modelu zahodí už převod (`DeltaReader`).
 */
final readonly class NewRow
{
    /**
     * @param  string  $tmpId  `tmp_id` od modelu, platí jen v tomto okně
     * @param  array<string, SlotValue>  $values  hodnoty podle pole řádku (`quantity`, `item`…)
     */
    public function __construct(public string $tmpId, public array $values = [])
    {
        if ($tmpId === '') {
            throw new InvalidArgumentException('Nový řádek nemá tmp_id.');
        }
    }
}
