<?php

namespace App\Domain\Crystallization\References;

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\ValueKinds;

/**
 * Kontrola id proti kontextu, který okno modelu poslalo (rozhodnutí manažera k PR #454): hodnota,
 * která odkazuje na člověka nebo položku ceníku mimo kontext, se zahodí jako
 * {@see DiscardReason::UnknownReference}. Platí pro změny, hodnoty nových řádků i možnosti otázek;
 * na co hodnota odkazuje, řekne její druh ({@see ValueKinds::reference()}), jádro se podle druhu
 * nevětví. Převod výstupu kontext nezná, proto kontrola běží až nad jeho výsledkem.
 */
final readonly class ReferenceCheck
{
    public function __construct(private ValueKinds $values) {}

    public function filter(WindowOutput $output, KnownReferences $known): WindowOutput
    {
        $discarded = $output->discarded;
        // Zahozené sbírá `keeps()` přes referenci, proto closure s `use (&…)`, ne arrow funkce.
        $keeps = function (string $slot, ?SlotValue $value) use ($known, &$discarded): bool {
            return $this->keeps($slot, $value, $known, $discarded);
        };
        $delta = $output->delta;
        $changes = array_values(array_filter($delta->changes, fn (SlotChange $change) => $keeps($change->slot, $change->value)));
        $rows = array_map(fn (NewRow $row) => new NewRow($row->tmpId, array_filter(
            $row->values,
            fn (SlotValue $value, string $field) => $keeps(RowSlot::newRowKey($row->tmpId, $field), $value),
            ARRAY_FILTER_USE_BOTH,
        )), $delta->newRows);
        $questions = array_map(fn (SlotQuestion $question) => $question->withOptions(array_values(array_filter(
            $question->options,
            fn (SlotValue $option) => $keeps($question->slot, $option),
        ))), $delta->questions);

        return new WindowOutput(new Delta($delta->sentenceKind, $changes, $delta->corrections, $questions, $rows), $discarded, $output->remainder, $output->ambiguous);
    }

    /**
     * Smí hodnota zůstat? Odkaz mimo kontext zapíše jako zahozený ke slotu `$slot`.
     *
     * @param  list<DiscardedEntry>  $discarded
     */
    private function keeps(string $slot, ?SlotValue $value, KnownReferences $known, array &$discarded): bool
    {
        $reference = $value === null ? null : $this->values->reference($value);

        if ($reference === null || $known->has($reference)) {
            return true;
        }

        $discarded[] = new DiscardedEntry($slot, DiscardReason::UnknownReference);

        return false;
    }
}
