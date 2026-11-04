<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Změny slotů z jednoho okna diktátu (`<Druh>Delta`, návrh §3.2), už převedené ze strict
 * schématu do doménových typů (`DeltaReader`). Jsou to jen změny, ne celý blok: slot, který
 * okno neuvádí, se nezměnil.
 *
 * Slot v řádku má klíč {@see RowSlot}: `rows[<row_id>]` pro řádek z dřívějšího okna,
 * `new_rows[<tmp_id>]` pro řádek z `newRows` téhož okna. `tmp_id` na `row_id` překládá jádro.
 */
final readonly class Delta
{
    /**
     * @param  string  $sentenceKind  druh věty, který model v okně vrátil (`sentence_kind`)
     * @param  list<SlotChange>  $changes  `changes`
     * @param  list<SlotCorrection>  $corrections  `corrections`
     * @param  list<SlotQuestion>  $questions  `questions`
     * @param  list<NewRow>  $newRows  `new_rows`
     */
    public function __construct(
        public string $sentenceKind,
        public array $changes = [],
        public array $corrections = [],
        public array $questions = [],
        public array $newRows = [],
    ) {}
}
