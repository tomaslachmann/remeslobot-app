<?php

namespace App\Domain\Dictation\Corrections;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Delta\SlotEntries;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Rows\WindowRows;
use App\Domain\Crystallization\Sentences\AcceptedValues;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Změny slotů, které jmenuje nejasná oprava, nejdou do stabilizátoru (rozhodnutí manažera k PR
 * #466): otázka se ptá, jestli změnit, takže blok změněný být nesmí, ani u kandidáta. Výjimkou je
 * slot, který má v témže průchodu vlastní opravu: o té rozhodne stabilizátor. Hodnota zůstane jako
 * návrh v možnostech otevřené opravy; návrh nemá hodnota druhu, který slot nebere, ani slot se dvěma
 * změnami, a obojí se zapíše do tahu, protože stabilizátor to neuvidí. Klíče `new_rows` přeloží na
 * `row_id` jako stabilizátor a slot řádku, který po okně blok nemá (i nový řádek druhu věty bez
 * řádků), se do opravy nedostane. Nový řádek vznikne i bez zadržených hodnot.
 */
final readonly class CorrectionHold
{
    public function __construct(private SentenceKinds $kinds) {}

    /**
     * Delta pro stabilizátor, otevřené opravy průchodu a co se zahodilo mimo stabilizátor.
     *
     * @return array{Delta, list<OpenCorrection>, list<DiscardedEntry>}
     */
    public function apply(WindowOutput $output, Block $block, Transcript $transcript): array
    {
        $delta = $output->delta;
        $slots = $this->kinds->get($delta->sentenceKind)->slots();
        $rows = WindowRows::add($block, $slots->holdsRows() ? $delta->newRows : []);
        $ambiguous = array_values(array_filter(array_map(fn (AmbiguousCorrection $correction) => self::inBlock($correction, $rows), $output->ambiguous)));
        $named = array_merge(...[[], ...array_map(fn (AmbiguousCorrection $correction) => $correction->slots, $ambiguous)]);

        if ($named === []) {
            return [$delta, [], []];
        }
        $held = array_values(array_diff($named, array_map(fn (SlotCorrection $correction) => self::keyIn($rows, $correction->slot), $delta->corrections)));
        $translated = array_map(fn (SlotChange $change) => $change->withSlot(self::keyIn($rows, $change->slot)), $delta->changes);
        [$accepted, , $wrongKinds] = AcceptedValues::filter($slots, [...$rows->changes, ...$translated], []);
        $repeated = array_map(strval(...), array_keys(SlotEntries::repeated(array_map(fn (SlotChange $change) => $change->slot, $accepted))));
        $proposals = array_values(array_filter($accepted, fn (SlotChange $change) => ! in_array($change->slot, $repeated, true)));

        return [
            self::withoutHeld($delta, $rows, $held),
            array_map(fn (AmbiguousCorrection $correction) => OpenCorrection::of($correction, $transcript, $proposals), $ambiguous),
            [
                ...array_filter($wrongKinds, fn (DiscardedEntry $entry) => in_array($entry->slot, $held, true)),
                ...array_map(fn (string $slot) => new DiscardedEntry($slot, DiscardReason::ConflictingEntries), array_intersect($repeated, $held)),
            ],
        ];
    }

    /**
     * Delta bez změn a hodnot nových řádků zadržených slotů.
     *
     * @param  list<string>  $held  klíče bloku
     */
    private static function withoutHeld(Delta $delta, WindowRows $rows, array $held): Delta
    {
        $isHeld = fn (string $key): bool => in_array($rows->resolveKey($key), $held, true);

        return new Delta(
            $delta->sentenceKind,
            array_values(array_filter($delta->changes, fn (SlotChange $change) => ! $isHeld($change->slot))),
            $delta->corrections,
            $delta->questions,
            array_map(fn (NewRow $row) => new NewRow($row->tmpId, array_filter(
                $row->values,
                fn (SlotValue $value, string $field) => ! $isHeld(RowSlot::newRowKey($row->tmpId, $field)),
                ARRAY_FILTER_USE_BOTH,
            )), $delta->newRows),
        );
    }

    /** Klíč v bloku; klíč, který do bloku nepatří, zůstane, jak ho model řekl. */
    private static function keyIn(WindowRows $rows, string $key): string
    {
        $resolved = $rows->resolveKey($key);

        return is_string($resolved) ? $resolved : $key;
    }

    /**
     * Oprava s klíči řádků bloku; `null`, když žádný jmenovaný slot do bloku nepatří. Každý slot
     * zůstane jednou: převod výstupu je dal jednou a dva klíče se na tentýž slot přeložit nemůžou.
     */
    private static function inBlock(AmbiguousCorrection $correction, WindowRows $rows): ?AmbiguousCorrection
    {
        $slots = array_values(array_filter(array_map($rows->resolveKey(...), $correction->slots), is_string(...)));

        return $slots === [] ? null : new AmbiguousCorrection($slots, $correction->segmentId, $correction->from, $correction->to);
    }
}
