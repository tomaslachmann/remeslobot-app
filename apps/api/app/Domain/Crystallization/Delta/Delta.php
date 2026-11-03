<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Změny slotů z jednoho okna diktátu (`<Veta>Delta`, návrh §3.2), už převedené ze strict
 * schématu do doménových typů. Jsou to jen změny, ne celý blok: slot, který okno neuvádí,
 * se nezměnil.
 *
 * TODO(#267): převod z výstupu modelu (klíče slotů v řádcích na {@see RowSlot}, `novy_radek`
 * s `tmp_id`, `zbytek`, přepnutí druhu věty) dodají moduly druhů vět; položku `opravy` se
 * dvěma sloty převod zahodí.
 * TODO(#268): po domluvení se zeptat na opravu se dvěma sloty, kterou převod zahodil (§3.4).
 */
final readonly class Delta
{
    /**
     * @param  string  $sentenceKind  druh věty, jehož schéma model v okně vyplnil (`veta`)
     * @param  list<SlotChange>  $changes  `zmeny`
     * @param  list<SlotCorrection>  $corrections  `opravy`
     * @param  list<SlotQuestion>  $questions  `nejasne`
     * @param  list<NewRow>  $newRows  `novy_radek`
     */
    public function __construct(
        public string $sentenceKind,
        public array $changes = [],
        public array $corrections = [],
        public array $questions = [],
        public array $newRows = [],
    ) {}
}
