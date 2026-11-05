<?php

namespace App\Domain\Dictation\Corrections;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Rows\WindowRows;
use App\Domain\Crystallization\Sentences\AcceptedValues;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Změny slotů, které jmenuje nejasná oprava, nejdou do stabilizátoru (rozhodnutí manažera k PR
 * #466): otázka se ptá, jestli změnit, takže blok změněný být nesmí, ani u kandidáta. Hodnota zůstane
 * jako návrh v možnostech otevřené opravy; slot, který do možností nepatří (druh hodnoty, který
 * slot nebere), návrh nemá. Klíče `new_rows` přeloží na `row_id` jako stabilizátor a slot řádku,
 * který po okně blok nemá, se do opravy nedostane. Nový řádek vznikne i bez zadržených hodnot.
 */
final readonly class CorrectionHold
{
    public function __construct(private SentenceKinds $kinds) {}

    /**
     * Delta pro stabilizátor a otevřené opravy průchodu.
     *
     * @return array{Delta, list<OpenCorrection>}
     */
    public function apply(WindowOutput $output, Block $block, Transcript $transcript): array
    {
        $delta = $output->delta;
        $rows = WindowRows::add($block, $delta->newRows);
        $ambiguous = array_values(array_filter(array_map(fn (AmbiguousCorrection $correction) => self::inBlock($correction, $rows), $output->ambiguous)));
        $named = array_merge(...[[], ...array_map(fn (AmbiguousCorrection $correction) => $correction->slots, $ambiguous)]);

        if ($named === []) {
            return [$delta, []];
        }
        $isNamed = fn (string $key): bool => in_array($rows->resolveKey($key), $named, true);
        $changes = array_map(fn (SlotChange $change) => is_string($key = $rows->resolveKey($change->slot)) ? $change->withSlot($key) : $change, $delta->changes);
        [$accepted] = AcceptedValues::filter($this->kinds->get($delta->sentenceKind)->slots(), [...$rows->changes, ...$changes], []);

        return [
            new Delta(
                $delta->sentenceKind,
                array_values(array_filter($delta->changes, fn (SlotChange $change) => ! $isNamed($change->slot))),
                $delta->corrections,
                $delta->questions,
                array_map(fn (NewRow $row) => new NewRow($row->tmpId, array_filter(
                    $row->values,
                    fn (SlotValue $value, string $field) => ! $isNamed(RowSlot::newRowKey($row->tmpId, $field)),
                    ARRAY_FILTER_USE_BOTH,
                )), $delta->newRows),
            ),
            array_map(fn (AmbiguousCorrection $correction) => OpenCorrection::of($correction, $transcript, $accepted), $ambiguous),
        ];
    }

    /** Oprava s klíči řádků bloku; `null`, když žádný jmenovaný slot do bloku nepatří. */
    private static function inBlock(AmbiguousCorrection $correction, WindowRows $rows): ?AmbiguousCorrection
    {
        $slots = array_values(array_unique(array_filter(array_map($rows->resolveKey(...), $correction->slots), is_string(...))));

        return $slots === [] ? null : new AmbiguousCorrection($slots, $correction->segmentId, $correction->from, $correction->to);
    }
}
