<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Corrections\CorrectionCheck;
use App\Domain\Crystallization\Delta\NamedSlots;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotEntries;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Rows\WindowRows;
use App\Domain\Crystallization\Sentences\AcceptedValues;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotState;

/**
 * Deterministický stabilizátor slotů (ADR 0042, návrh §3.3): čistá funkce nad stavem slotů
 * a změnami z jednoho okna. Rozhoduje, kdy slot ztuhne a kdy se smí změnit; text přepisu
 * nečte. Pravidla nad hodnotou volá přes modul druhu věty a podle druhu se nevětví.
 *
 * - Slot s hodnotou ztuhne, když ho další okno neuvede ve `changes` ani v `questions`;
 *   prázdný slot neztuhne nikdy a slot držený oknem ({@see DictationWindow::$unfrozenSlots}) taky ne.
 * - Ztuhlý slot změní jen oprava ověřená {@see CorrectionCheck} se změnou téhož slotu.
 * - `questions` z modelu udělá nejasný slot s otázkou; zamčený slot kód nezmění.
 * - Změna slotu, který jmenuje nejasná oprava okna ({@see DictationWindow::$ambiguous}), do bloku
 *   nejde: otázka se teprve zeptá, jestli změnit. Vrátí se jako návrh ({@see WindowResult::$proposed})
 *   a slot v tomto okně neztuhne. Slot s vlastní opravou v tomtéž okně se změní, a návrhem
 *   zůstane, jen když kontrola opravu odmítne.
 * - Nový řádek dostane `row_id` od bloku a položky okna na něj odkazují přes `tmp_id`;
 *   slot v řádku, který blok před oknem neznal, se zahodí ({@see WindowRows}).
 * - Jiný druh věty, než blok měl, přepne blok na nový druh ({@see Block::withSentenceKind()});
 *   sloty i jejich stav zůstanou, platí ale jen sloty druhu. Položka ke slotu, který druh nemá,
 *   se zahodí (`unknown_slot`), stejně jako položka ke slotu, který vyplní jen kód
 *   ({@see SentenceSlots::modelHolds()}); hodnota druhu, který slot nebere, taky (`wrong_value_kind`).
 *   Druh věty bez řádků nové řádky nezaloží.
 */
final readonly class Stabilizer
{
    public function __construct(private SentenceKinds $kinds) {}

    public function apply(Block $block, DictationWindow $window): WindowResult
    {
        $kind = $this->kinds->get($window->delta->sentenceKind);
        $slots = $kind->slots();
        $newRows = $slots->holdsRows() ? $window->delta->newRows : [];
        $rows = WindowRows::add($block->withSentenceKind($kind->name()), $newRows);
        [$delta, $resolveDiscarded] = $rows->resolve($window->delta);
        [$changes, $questions, $wrongKinds] = AcceptedValues::filter($slots, [...$rows->changes, ...$delta->changes], $delta->questions);
        $discarded = [...($slots->holdsRows() ? [] : WindowRows::rowless($window->delta->newRows)), ...$resolveDiscarded, ...$wrongKinds];
        $block = $rows->block;
        $ambiguous = $rows->resolveAmbiguous($window->ambiguous);
        $named = NamedSlots::of($ambiguous);
        $mentioned = [];
        $proposed = [];

        foreach (SlotEntries::of($changes, $delta->corrections, $questions) as $key => $entries) {
            $key = (string) $key;

            if (! $slots->modelHolds($key)) {
                $discarded[] = new DiscardedEntry($key, DiscardReason::UnknownSlot);

                continue;
            }

            $slot = $block->slot($key);
            $proposal = in_array($key, $named, true) ? self::proposal($slot, $entries) : null;
            $heldBack = $proposal !== null && $entries->correction === null;
            [$slot, $reasons] = $this->resolve($slot, $heldBack ? $entries->withoutChange() : $entries, $window, $kind);

            if ($proposal !== null && ($heldBack || $reasons !== [])) {
                $proposed[] = $proposal;
            }
            $block = $block->with($slot);
            $mentioned[$key] = $entries->mentions();

            foreach ($reasons as $reason) {
                $discarded[] = new DiscardedEntry($key, $reason);
            }
        }

        return new WindowResult($this->freeze($block, $slots, $mentioned, [...$window->unfrozenSlots, ...$named], $window), $discarded, $ambiguous, $proposed);
    }

    /**
     * Změna, kterou může jmenovaný slot dostat jako návrh: zamčený slot a rozpor návrh nemají.
     */
    private static function proposal(Slot $slot, SlotEntries $entries): ?SlotChange
    {
        return $entries->conflicting || $slot->state === SlotState::Locked ? null : $entries->change;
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
     * Kandidáti druhu věty, které okno neuvedlo ani nedrží, ztuhnou za posledním segmentem, který
     * model viděl. Sloty jiného druhu model v okně neviděl, takže zůstanou, jak jsou.
     *
     * @param  array<string, bool>  $mentioned
     * @param  list<string>  $unfrozen
     */
    private function freeze(Block $block, SentenceSlots $slots, array $mentioned, array $unfrozen, DictationWindow $window): Block
    {
        foreach ($block->slots() as $slot) {
            if ($slot->canFreeze() && $slots->holds($slot->key) && ! ($mentioned[$slot->key] ?? false) && ! in_array($slot->key, $unfrozen, true)) {
                $block = $block->with($slot->frozen($window->transcript->last()->id));
            }
        }

        return $block;
    }
}
