<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Crystallization\Block;

/** Výsledek průchodu diktátu: blok po stabilizátoru a co z průchodu patří k diktátu. */
final readonly class PassResult
{
    /**
     * @param  list<list<string>>  $corrections  opravy, které jmenovaly víc slotů (klíče slotů každé z nich)
     * @param  string  $remainder  co model do slotů nedal
     */
    public function __construct(
        public Block $block,
        public string $turnId,
        public array $corrections = [],
        public string $remainder = '',
    ) {}
}
