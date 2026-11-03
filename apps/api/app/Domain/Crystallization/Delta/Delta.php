<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Změny slotů z jednoho okna diktátu (`<Veta>Delta`, návrh §3.2), už převedené ze strict
 * schématu do doménových typů. Jsou to jen změny, ne celý blok: slot, který okno neuvádí,
 * se nezměnil.
 *
 * Slot v řádku má klíč {@see RowSlot}: `rows[<row_id>]` pro řádek z dřívějšího okna,
 * `new_rows[<tmp_id>]` pro řádek z `newRows` téhož okna. `tmp_id` na `row_id` překládá jádro.
 *
 * TODO(#267): převod z výstupu modelu dodají moduly druhů vět: sloty v řádcích na klíče
 * {@see RowSlot} (`row_id` i `tmp_id` beze změny, nic nepřekládá), `novy_radek` na {@see NewRow}
 * s `tmp_id` a hodnotami polí, `zbytek`, přepnutí druhu věty. Položku `opravy` se dvěma sloty
 * zahodí a vrátí vedle delty jako `DiscardedEntry` s `DiscardReason::CorrectionMultipleSlots`.
 * TODO(#268): zahozené položky převodu zapsat do tahu spolu s `WindowResult::$discarded`
 * a po domluvení se zeptat na opravu se dvěma sloty (§3.4).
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
