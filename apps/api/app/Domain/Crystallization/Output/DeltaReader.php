<?php

namespace App\Domain\Crystallization\Output;

use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Delta\SlotEntries;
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
 * nečte. Každou hodnotu napřed převede z jednotky modelu do jednotky bloku ({@see ValueKinds::fromModel()},
 * cena z korun na haléře), až pak ji ověří a přečte. Zahodí jen to, co do doménových typů nejde:
 *
 * - hodnota, kterou její druh neuzná (prázdné id…): {@see DiscardReason::InvalidValue}; slot uvedený
 *   víckrát je rozpor, který má přednost ({@see SlotEntries::repeated()}), takže jeho hodnoty se
 *   nekontrolují a rozpor pozná stabilizátor (v nových řádcích už převod),
 * - oprava, která jmenuje víc slotů: jedna {@see DiscardReason::CorrectionMultipleSlots} na každý
 *   jmenovaný slot (oprava mění právě jeden slot, návrh §3.4) a celá jako {@see AmbiguousCorrection}
 *   pro otázku po domluvení; oprava bez slotu se jen vynechá,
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
        $ambiguous = [];
        $questions = [];
        $asked = OutputFields::objects($output, 'questions');
        $repeated = self::repeated($asked);

        foreach ($asked as $question) {
            $questions[] = $this->question($question, isset($repeated[OutputFields::string($question, 'slot')]), $discarded);
        }

        $delta = new Delta(
            OutputFields::string($output, 'sentence_kind'),
            $this->changes(OutputFields::objects($output, 'changes'), $discarded),
            $this->corrections(OutputFields::objects($output, 'corrections'), $discarded, $ambiguous),
            $questions,
            $this->newRows(OutputFields::objects($output, 'new_rows'), $discarded),
        );

        return new WindowOutput($delta, $discarded, OutputFields::string($output, 'remainder'), $ambiguous);
    }

    /**
     * Platí hodnota pro svůj druh? Neplatnou zapíše jako zahozenou ke slotu `$slot`.
     *
     * @param  array<string, mixed>  $value
     * @param  list<DiscardedEntry>  $discarded
     */
    private function valid(array $value, string $slot, array &$discarded): bool
    {
        if ($this->values->valid($value)) {
            return true;
        }

        $discarded[] = new DiscardedEntry($slot, DiscardReason::InvalidValue);

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @param  list<DiscardedEntry>  $discarded
     * @return list<SlotChange>
     */
    private function changes(array $changes, array &$discarded): array
    {
        $read = [];
        $repeated = self::repeated($changes);

        foreach ($changes as $change) {
            $slot = OutputFields::string($change, 'slot');
            $value = $this->values->fromModel(OutputFields::object($change, 'value'));

            if (isset($repeated[$slot]) || $this->valid($value, $slot, $discarded)) {
                $read[] = SlotChange::of($slot, $this->values->read($value));
            }
        }

        return $read;
    }

    /**
     * Sloty, které seznam okna (`changes`, `questions`) uvádí víckrát.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array<string, true>
     */
    private static function repeated(array $entries): array
    {
        return SlotEntries::repeated(array_map(fn (array $entry) => OutputFields::string($entry, 'slot'), $entries));
    }

    /**
     * @param  list<array<string, mixed>>  $corrections
     * @param  list<DiscardedEntry>  $discarded
     * @param  list<AmbiguousCorrection>  $ambiguous
     * @return list<SlotCorrection>
     */
    private function corrections(array $corrections, array &$discarded, array &$ambiguous): array
    {
        $read = [];

        foreach ($corrections as $correction) {
            $slots = array_values(array_unique(OutputFields::strings($correction, 'slots')));
            [$segment, $from, $to] = [OutputFields::string($correction, 'segment_id'), OutputFields::int($correction, 'from'), OutputFields::int($correction, 'to')];

            if (count($slots) === 1) {
                $read[] = new SlotCorrection($slots[0], $segment, $from, $to);
            } elseif ($slots !== []) {
                $ambiguous[] = new AmbiguousCorrection($slots, $segment, $from, $to);
                array_push($discarded, ...array_map(fn (string $slot) => new DiscardedEntry($slot, DiscardReason::CorrectionMultipleSlots), $slots));
            }
        }

        return $read;
    }

    /**
     * @param  array<string, mixed>  $question
     * @param  list<DiscardedEntry>  $discarded
     */
    private function question(array $question, bool $conflicting, array &$discarded): SlotQuestion
    {
        $slot = OutputFields::string($question, 'slot');
        $options = [];

        foreach (array_map($this->values->fromModel(...), OutputFields::objects($question, 'options')) as $option) {
            $value = $conflicting || $this->valid($option, $slot, $discarded) ? $this->values->read($option) : null;

            if ($value instanceof SlotValue) {
                $options[] = $value;
            }
        }

        return new SlotQuestion($slot, OutputFields::string($question, 'question'), $options);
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
            $values = $this->rowValues($tmpId, OutputFields::objects($row, 'values'), $discarded);

            if ($tmpId !== '') {
                $read[] = new NewRow($tmpId, $values);
            } else {
                array_push($discarded, ...array_map(fn (string $field) => new DiscardedEntry(RowSlot::newRowKey('', $field), DiscardReason::UnknownRow), array_keys($values)));
            }
        }

        return $read;
    }

    /**
     * Hodnoty polí nového řádku; pole uvedené víckrát je rozpor.
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  list<DiscardedEntry>  $discarded
     * @return array<string, SlotValue>
     */
    private function rowValues(string $tmpId, array $entries, array &$discarded): array
    {
        $byField = [];
        $values = [];

        foreach ($entries as $entry) {
            $byField[OutputFields::string($entry, 'field')][] = $this->values->fromModel(OutputFields::object($entry, 'value'));
        }

        foreach ($byField as $field => $fieldValues) {
            $key = RowSlot::newRowKey($tmpId, (string) $field);

            if (count($fieldValues) > 1) {
                $discarded[] = new DiscardedEntry($key, DiscardReason::ConflictingEntries);
            } elseif ($this->valid($fieldValues[0], $key, $discarded) && ($value = $this->values->read($fieldValues[0])) !== null) {
                $values[(string) $field] = $value;
            }
        }

        return $values;
    }
}
