<?php

namespace App\Domain\Memories\Recall;

/**
 * Co se Báře vybavilo (návrh vybavování v #285): věci od nejnovější a kolik dalších se už
 * nevešlo, aby věděla, že je má kde dohledat.
 */
final readonly class Recollection
{
    /**
     * @param  list<Recalled>  $items
     */
    public function __construct(
        public array $items,
        public int $omitted,
    ) {}
}
