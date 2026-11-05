<?php

namespace App\Domain\Crystallization\Rows;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotEntry;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;

/**
 * Řádky jednoho okna (ADR 0042, M2; rozhodnutí 7 k PR #346: `row_id` přiděluje jen jádro).
 * Nové řádky dostanou `row_id` od bloku a jejich hodnoty jdou dál jako změny slotů. Položky
 * delty smí odkazovat jen na řádek, který blok znal před oknem (`rows[<row_id>]`), nebo na
 * nový řádek okna přes jeho `tmp_id` (`new_rows[<tmp_id>]`); `row_id` přidělený v tomtéž
 * okně model znát nemohl, takže se jako neznámý řádek zahodí.
 */
final readonly class WindowRows
{
    /**
     * @param  Block  $block  blok i s novými řádky okna
     * @param  list<SlotChange>  $changes  hodnoty nových řádků jako změny slotů
     * @param  Block  $known  blok před oknem: řádky, na které model mohl odkázat `row_id`
     * @param  array<string, string|null>  $tmpRows  `tmp_id` → přidělený `row_id`; `null` u `tmp_id` víc řádků
     */
    private function __construct(
        public Block $block,
        public array $changes,
        private Block $known,
        private array $tmpRows,
    ) {}

    /** @param  list<NewRow>  $newRows */
    public static function add(Block $block, array $newRows): self
    {
        $known = $block;
        $changes = [];
        $tmpRows = [];

        foreach ($newRows as $row) {
            $rowId = $block->nextRowId();
            $block = $block->withRow($rowId);
            $tmpRows[$row->tmpId] = array_key_exists($row->tmpId, $tmpRows) ? null : $rowId;

            foreach ($row->values as $field => $value) {
                $changes[] = SlotChange::set(RowSlot::key($rowId, (string) $field), $value);
            }
        }

        return new self($block, $changes, $known, $tmpRows);
    }

    /**
     * Nové řádky okna u druhu věty, který řádky nemá: řádek nevznikne (`row_id` se nepřidělí)
     * a jeho hodnoty se zahodí pod klíčem `new_rows[<tmp_id>].<pole>`.
     *
     * @param  list<NewRow>  $newRows
     * @return list<DiscardedEntry>
     */
    public static function rowless(array $newRows): array
    {
        $discarded = [];

        foreach ($newRows as $row) {
            foreach (array_keys($row->values) as $field) {
                $discarded[] = new DiscardedEntry(RowSlot::newRowKey($row->tmpId, (string) $field), DiscardReason::UnknownSlot);
            }
        }

        return $discarded;
    }

    /**
     * Položky delty s klíči přeloženými na řádky bloku a zahozené položky, jedna na klíč.
     *
     * @return array{Delta, list<DiscardedEntry>}
     */
    public function resolve(Delta $delta): array
    {
        $discarded = [];
        $resolved = new Delta(
            $delta->sentenceKind,
            $this->resolveEntries($delta->changes, $discarded),
            $this->resolveEntries($delta->corrections, $discarded),
            $this->resolveEntries($delta->questions, $discarded),
        );

        return [$resolved, array_values($discarded)];
    }

    /**
     * Nejasné opravy s klíči přeloženými na řádky bloku. Slot, který do bloku nepatří, oprava
     * nejmenuje; oprava bez jediného takového slotu vypadne.
     *
     * @param  list<AmbiguousCorrection>  $corrections
     * @return list<AmbiguousCorrection>
     */
    public function resolveAmbiguous(array $corrections): array
    {
        $resolved = [];

        foreach ($corrections as $correction) {
            $slots = array_values(array_filter(array_map($this->resolveKey(...), $correction->slots), is_string(...)));

            if ($slots !== []) {
                $resolved[] = new AmbiguousCorrection($slots, $correction->segmentId, $correction->from, $correction->to);
            }
        }

        return $resolved;
    }

    /**
     * @template T of SlotEntry
     *
     * @param  list<T>  $entries
     * @param  array<string, DiscardedEntry>  $discarded
     * @return list<T>
     */
    private function resolveEntries(array $entries, array &$discarded): array
    {
        $resolved = [];

        foreach ($entries as $entry) {
            $key = $this->resolveKey($entry->slot);

            if ($key instanceof DiscardReason) {
                $discarded[$entry->slot] ??= new DiscardedEntry($entry->slot, $key);
            } else {
                $resolved[] = $entry->withSlot($key);
            }
        }

        return $resolved;
    }

    /** Klíč slotu v bloku po okně, nebo důvod, proč položka do bloku nepatří. */
    private function resolveKey(string $key): string|DiscardReason
    {
        $tmpId = RowSlot::tmpId($key);

        if ($tmpId === null) {
            return $this->known->canHold($key) ? $key : DiscardReason::UnknownRow;
        }

        if (! array_key_exists($tmpId, $this->tmpRows)) {
            return DiscardReason::UnknownRow;
        }

        $rowId = $this->tmpRows[$tmpId];

        return $rowId === null ? DiscardReason::DuplicateTmpId : RowSlot::inRow($key, $rowId);
    }
}
