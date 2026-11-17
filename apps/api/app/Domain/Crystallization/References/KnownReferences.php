<?php

namespace App\Domain\Crystallization\References;

/**
 * Id z kontextu firmy, která okno diktátu poslalo modelu, rozdělená podle druhu (lidé, položky
 * ceníku). Hodnota smí odkazovat jen na id svého druhu ({@see ReferenceCheck}); model id opisuje,
 * takže se porovnávají přesně.
 */
final readonly class KnownReferences
{
    /** @var array<string, array<string, true>> */
    private array $ids;

    /** @param  array<string, list<string>>  $ids  id z kontextu podle druhu odkazu */
    public function __construct(array $ids)
    {
        $this->ids = array_map(fn (array $pool) => array_fill_keys($pool, true), $ids);
    }

    public function has(Reference $reference): bool
    {
        return isset($this->ids[$reference->pool][$reference->id]);
    }
}
