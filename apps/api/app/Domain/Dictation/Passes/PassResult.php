<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Dictation\Corrections\OpenCorrection;

/** Výsledek průchodu diktátu: blok po stabilizátoru a co z průchodu patří k diktátu. */
final readonly class PassResult
{
    /**
     * @param  list<OpenCorrection>  $raised  opravy, které jmenovaly víc slotů
     * @param  list<SlotCorrection>  $resolved  opravy jednoho slotu, které stabilizátor přijal
     * @param  string  $remainder  co model do slotů nedal
     */
    public function __construct(
        public Block $block,
        public string $turnId,
        public array $raised = [],
        public array $resolved = [],
        public string $remainder = '',
    ) {}

    /** Po sobě jdoucí otázky téhož tahu (Router, pak druh věty): blok a zbytek z pozdější. */
    public function then(self $later): self
    {
        return new self($later->block, $later->turnId, [...$this->raised, ...$later->raised], [...$this->resolved, ...$later->resolved], $later->remainder);
    }
}
