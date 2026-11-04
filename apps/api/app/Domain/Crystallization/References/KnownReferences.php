<?php

namespace App\Domain\Crystallization\References;

/**
 * Id z kontextu firmy, které okno diktátu poslalo modelu (lidé, položky ceníku). Hodnota smí
 * odkazovat jen na ně ({@see ReferenceCheck}); model id opisuje, takže se porovnávají přesně.
 */
final readonly class KnownReferences
{
    /** @var array<string, true> */
    private array $ids;

    /** @param  list<string>  $ids */
    public function __construct(array $ids)
    {
        $this->ids = array_fill_keys($ids, true);
    }

    public function has(string $id): bool
    {
        return isset($this->ids[$id]);
    }
}
