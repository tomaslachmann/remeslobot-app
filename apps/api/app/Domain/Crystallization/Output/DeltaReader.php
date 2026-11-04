<?php

namespace App\Domain\Crystallization\Output;

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Schemas\DeltaSchema;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\ValueKinds;

/**
 * Převod výstupu `<Druh>Delta` ({@see DeltaSchema}), který už ověřil port, na {@see Delta}.
 * Klíče slotů ani `row_id`/`tmp_id` nepřekládá (to dělá jádro ve stabilizátoru), text přepisu
 * nečte. Zahodí jen to, co do doménových typů nejde:
 *
 * - oprava, která jmenuje víc slotů: jedna {@see DiscardReason::CorrectionMultipleSlots} na každý
 *   jmenovaný slot (oprava mění právě jeden slot, návrh §3.4); oprava bez slotu se jen vynechá,
 * - nový řádek bez `tmp_id`: jeho hodnoty jako {@see DiscardReason::UnknownRow},
 * - pole nového řádku uvedené víckrát: {@see DiscardReason::ConflictingEntries}.
 *
 * Smazání (`clear`) v novém řádku ani v možnostech otázky nic neznamená a vynechá se.
 */
final readonly class DeltaReader
{
    public function __construct(private ValueKinds $values) {}

    /** @param  array<string, mixed>  $output */
    public function read(array $output): WindowOutput
    {
        $discarded = [];
        $delta = new Delta(
            OutputFields::string($output, 'sentence_kind'),
            array_map($this->change(...), OutputFields::objects($output, 'changes')),
            $this->corrections(OutputFields::objects($output, 'corrections'), $discarded),
            array_map($this->question(...), OutputFields::objects($output, 'questions')),
            $this->newRows(OutputFields::objects($output, 'new_rows'), $discarded),
        );

        return new WindowOutput($delta, $discarded, OutputFields::string($output, 'remainder'));
    }

    /** @param  array<string, mixed>  $change */
    private function change(array $change): SlotChange
    {
        return SlotChange::of(OutputFields::string($change, 'slot'), $this->values->read(OutputFields::object($change, 'value')));
    }

    /**
     * @param  list<array<string, mixed>>  $corrections
     * @param  list<DiscardedEntry>  $discarded
     * @return list<SlotCorrection>
     */
    private function corrections(array $corrections, array &$discarded): array
    {
        $read = [];

        foreach ($corrections as $correction) {
            $slots = array_values(array_unique(OutputFields::strings($correction, 'slots')));

            if (count($slots) === 1) {
                $read[] = new SlotCorrection(
                    $slots[0],
                    OutputFields::string($correction, 'segment_id'),
                    OutputFields::int($correction, 'from'),
                    OutputFields::int($correction, 'to'),
                );
            } elseif (count($slots) > 1) {
                array_push($discarded, ...array_map(fn (string $slot) => new DiscardedEntry($slot, DiscardReason::CorrectionMultipleSlots), $slots));
            }
        }

        return $read;
    }

    /** @param  array<string, mixed>  $question */
    private function question(array $question): SlotQuestion
    {
        $options = array_map($this->values->read(...), OutputFields::objects($question, 'options'));

        return new SlotQuestion(
            OutputFields::string($question, 'slot'),
            OutputFields::string($question, 'question'),
            array_values(array_filter($options, fn (?SlotValue $option) => $option !== null)),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<DiscardedEntry>  $discarded
     * @return list<NewRow>
     */
    private function newRows(array $rows, array &$discarded): array
    {
        $read = [];

        foreach ($rows as $row) {
            $tmpId = OutputFields::string($row, 'tmp_id');
            $byField = [];
            $values = [];

            foreach (OutputFields::objects($row, 'values') as $entry) {
                $byField[OutputFields::string($entry, 'field')][] = OutputFields::object($entry, 'value');
            }

            foreach ($byField as $field => $entries) {
                $field = (string) $field;
                $value = count($entries) === 1 ? $this->values->read($entries[0]) : null;

                if (count($entries) > 1) {
                    $discarded[] = new DiscardedEntry(RowSlot::newRowKey($tmpId, $field), DiscardReason::ConflictingEntries);
                } elseif ($value !== null) {
                    $values[$field] = $value;
                }
            }

            if ($tmpId !== '') {
                $read[] = new NewRow($tmpId, $values);
            } else {
                array_push($discarded, ...array_map(fn (string $field) => new DiscardedEntry(RowSlot::newRowKey('', $field), DiscardReason::UnknownRow), array_keys($values)));
            }
        }

        return $read;
    }
}
