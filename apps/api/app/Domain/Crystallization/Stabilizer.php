<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Corrections\CorrectionCheck;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotEntries;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Deterministický stabilizátor slotů (ADR 0042, návrh §3.3): čistá funkce nad stavem slotů
 * a změnami z jednoho okna. Rozhoduje, kdy slot ztuhne a kdy se smí změnit; text přepisu
 * nečte. Pravidla nad hodnotou volá přes modul druhu věty a podle druhu se nevětví.
 *
 * - Slot s hodnotou ztuhne, když ho další okno neuvede ve `zmeny` ani v `nejasne`;
 *   prázdný slot neztuhne nikdy.
 * - Ztuhlý slot změní jen oprava ověřená {@see CorrectionCheck} se změnou téhož slotu.
 * - `nejasne` z modelu udělá nejasný slot s otázkou; zamčený slot kód nezmění.
 * - Nový řádek dostane `row_id` od bloku; slot v řádku, který blok nezná, se zahodí.
 */
final readonly class Stabilizer
{
    public function __construct(private SentenceKinds $kinds) {}

    public function apply(Block $block, DictationWindow $window): WindowResult
    {
        $kind = $this->kinds->get($window->delta->sentenceKind);
        $delta = $window->delta;
        [$block, $rowChanges] = $this->addRows($block, $delta->newRows);
        $discarded = [];
        $mentioned = [];

        foreach (SlotEntries::of([...$rowChanges, ...$delta->changes], $delta->corrections, $delta->questions) as $key => $entries) {
            $key = (string) $key;

            if (! $block->canHold($key)) {
                $discarded[] = new DiscardedEntry($key, DiscardReason::UnknownRow);

                continue;
            }

            [$slot, $reasons] = $this->resolve($block->slot($key), $entries, $window, $kind);
            $block = $block->with($slot);
            $mentioned[$key] = $entries->mentions();

            foreach ($reasons as $reason) {
                $discarded[] = new DiscardedEntry($key, $reason);
            }
        }

        return new WindowResult($this->freeze($block, $mentioned, $window->transcript), $discarded);
    }

    /**
     * Nové řádky okna: blok jim přidělí `row_id` a jejich hodnoty jdou dál jako změny slotů.
     *
     * @param  list<NewRow>  $newRows
     * @return array{Block, list<SlotChange>}
     */
    private function addRows(Block $block, array $newRows): array
    {
        $changes = [];

        foreach ($newRows as $row) {
            $rowId = $block->nextRowId();
            $block = $block->withRow($rowId);

            foreach ($row->values as $field => $value) {
                $changes[] = SlotChange::set(RowSlot::key($rowId, (string) $field), $value);
            }
        }

        return [$block, $changes];
    }

    /**
     * Položky okna k jednomu slotu: nový slot a důvody zahozených položek.
     *
     * @return array{Slot, list<DiscardReason>}
     */
    private function resolve(Slot $slot, SlotEntries $entries, DictationWindow $window, SentenceKind $kind): array
    {
        if ($slot->state === SlotState::Locked) {
            return [$slot, [DiscardReason::Locked]];
        }

        if ($entries->conflicting) {
            return [$slot, [DiscardReason::ConflictingEntries]];
        }

        $frozen = $slot->state === SlotState::Frozen;
        $change = $entries->change;

        if ($change === null) {
            return $this->resolveWithoutChange($slot, $entries, $frozen);
        }

        if ($frozen && ($reason = CorrectionCheck::reason($slot, $entries->correction, $window->transcript)) !== null) {
            return [$slot, [$reason]];
        }

        $next = $frozen ? $slot->corrected($change->value) : $slot->changed($change->value);

        if ($entries->question !== null) {
            $next = $next->unclear($entries->question);
        }

        $ruleQuestion = $next->value === null ? null : $kind->questionFor($next->key, $next->value, $window->context);

        return [$ruleQuestion === null ? $next : $next->unclear($ruleQuestion), []];
    }

    /**
     * Okno slot uvádí bez změny: oprava bez změny se zahodí, nejasnost změní jen slot,
     * který ještě neztuhl.
     *
     * @return array{Slot, list<DiscardReason>}
     */
    private function resolveWithoutChange(Slot $slot, SlotEntries $entries, bool $frozen): array
    {
        $reasons = $entries->correction === null ? [] : [DiscardReason::CorrectionWithoutChange];

        if ($entries->question === null) {
            return [$slot, $reasons];
        }

        if ($frozen) {
            return [$slot, [...$reasons, DiscardReason::FrozenWithoutCorrection]];
        }

        return [$slot->unclear($entries->question), $reasons];
    }

    /**
     * Kandidáti, které okno neuvedlo, ztuhnou za posledním segmentem, který model viděl.
     *
     * @param  array<string, bool>  $mentioned
     */
    private function freeze(Block $block, array $mentioned, Transcript $transcript): Block
    {
        foreach ($block->slots() as $slot) {
            if ($slot->canFreeze() && ! ($mentioned[$slot->key] ?? false)) {
                $block = $block->with($slot->frozen($transcript->last()->id));
            }
        }

        return $block;
    }
}
