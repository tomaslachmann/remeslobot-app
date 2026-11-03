<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;

/*
 * Property test stabilizátoru (návrh §6.2): nad náhodnými posloupnostmi oken se ztuhlý slot
 * změní jen s `opravy`, jejichž segment přišel po ztuhnutí, rozsah je uvnitř segmentu a nová
 * hodnota je ve `zmeny`. Kdy slot ztuhl a za kterým segmentem, neříká stabilizátor, ale
 * nezávislý stínový model v testu podle návrhu §3.3. Generátor míchá platné i neplatné opravy,
 * rozpory, nejasnosti, mazání, nevěrohodné hodnoty a zamčení. Seed je v chybové zprávě,
 * případ jde zopakovat.
 */

const PROPERTY_SLOTS = ['kdo', 'mnozstvi', 'cena'];

// Běhy mezer, tabulátor, konec řádku i pevná mezera: rozsah se počítá nad textem tak, jak je.
const PROPERTY_TEXTS = ['dvě hodiny', 'ne počkej, tři', 'Novák  ne, Dvořák', "  dvě\thodiny ", "tři\u{00A0}\u{00A0}metry", "ne\n\npočkej", 'a pak ještě baterie za čtrnáct set'];

/** Náhodné okno: nové segmenty a delta, která na ně (i mimo ně) odkazuje. */
function randomDelta(Randomizer $random, DictationRun $run): Delta
{
    for ($i = $random->getInt(1, 2); $i > 0; $i--) {
        $run->segment(PROPERTY_TEXTS[$random->getInt(0, count(PROPERTY_TEXTS) - 1)]);
    }

    $segmentIds = [...array_map(fn (TranscriptSegment $segment) => $segment->id, $run->segments()), 's99'];
    $changes = $corrections = $questions = [];

    foreach (PROPERTY_SLOTS as $slot) {
        for ($i = $random->getInt(0, 9) === 0 ? 2 : 1; $i > 0; $i--) {
            if ($random->getInt(0, 2) === 0) {
                $value = $random->getInt(0, 9) === 0 ? FakeSentenceKind::IMPLAUSIBLE : (string) $random->getInt(1, 5);
                $changes[] = $random->getInt(0, 4) === 0 ? SlotChange::clear($slot) : SlotChange::set($slot, DictationRun::value($value));
            }

            if ($random->getInt(0, 2) === 0) {
                $from = $random->getInt(-1, 12);
                $corrections[] = new SlotCorrection($slot, $segmentIds[$random->getInt(0, count($segmentIds) - 1)], $from, $from + $random->getInt(0, 8));
            }

            if ($random->getInt(0, 6) === 0) {
                $questions[] = new SlotQuestion($slot, 'Který?');
            }
        }
    }

    return new Delta(FakeSentenceKind::NAME, $changes, $corrections, $questions);
}

/**
 * Položky delty k jednomu slotu.
 *
 * @template T of SlotChange|SlotCorrection|SlotQuestion
 *
 * @param  list<T>  $entries
 * @return list<T>
 */
function entriesFor(array $entries, string $slot): array
{
    return array_values(array_filter($entries, fn (SlotChange|SlotCorrection|SlotQuestion $entry) => $entry->slot === $slot));
}

/**
 * Oracle nezávislý na stabilizátoru: má delta pro slot jedinou změnu a jedinou opravu,
 * jejíž segment přišel po `$afterSegment` a rozsah uvnitř textu segmentu cituje víc než bílé znaky?
 *
 * @param  list<TranscriptSegment>  $segments
 */
function provesCorrection(Delta $delta, string $slot, string $afterSegment, array $segments): bool
{
    $corrections = entriesFor($delta->corrections, $slot);

    if (count(entriesFor($delta->changes, $slot)) !== 1 || count($corrections) !== 1 || count(entriesFor($delta->questions, $slot)) > 1) {
        return false;
    }

    $ids = array_map(fn (TranscriptSegment $segment) => $segment->id, $segments);
    $position = array_search($corrections[0]->segmentId, $ids, true);
    $correction = $corrections[0];

    if ($position === false || $position <= array_search($afterSegment, $ids, true)) {
        return false;
    }

    $characters = mb_str_split($segments[$position]->text);
    $quoted = array_slice($characters, max($correction->from, 0), max($correction->to - $correction->from, 0));

    return $correction->from >= 0 && $correction->to > $correction->from && $correction->to <= count($characters)
        && array_filter($quoted, fn (string $character) => ! IntlChar::isUWhiteSpace($character)) !== [];
}

/** @return array{state: SlotState, value: ?SlotValue, previous: ?SlotValue, frozenAfter: ?string} */
function shadowEmpty(): array
{
    return ['state' => SlotState::Empty, 'value' => null, 'previous' => null, 'frozenAfter' => null];
}

/**
 * Stínový model jednoho slotu po okně, podle návrhu §3.3 a rozhodnutí k PR #346, bez čtení
 * stabilizátoru: zamčený se nemění; rozpor nemění nic; ztuhlý mění jen doložená oprava a pak
 * je kandidát s předchozí hodnotou; nejasnost bez změny mění jen slot, který neztuhl; kandidát,
 * kterého okno neuvedlo ve `zmeny` ani v `nejasne`, ztuhne za posledním segmentem okna.
 *
 * @param  array{state: SlotState, value: ?SlotValue, previous: ?SlotValue, frozenAfter: ?string}  $old
 * @param  list<TranscriptSegment>  $segments
 * @return array{state: SlotState, value: ?SlotValue, previous: ?SlotValue, frozenAfter: ?string}
 */
function shadowSlot(array $old, string $slot, Delta $delta, array $segments): array
{
    $changes = entriesFor($delta->changes, $slot);
    $questions = entriesFor($delta->questions, $slot);
    $single = count($changes) <= 1 && count(entriesFor($delta->corrections, $slot)) <= 1 && count($questions) <= 1;
    $frozen = $old['state'] === SlotState::Frozen;
    $new = $old;

    if ($old['state'] !== SlotState::Locked && $single) {
        $change = $changes[0] ?? null;

        if ($change !== null && (! $frozen || provesCorrection($delta, $slot, (string) $old['frozenAfter'], $segments))) {
            $unclear = $questions !== [] || $change->value == DictationRun::value(FakeSentenceKind::IMPLAUSIBLE);
            $state = $change->value === null ? SlotState::Empty : SlotState::Candidate;
            $new = ['state' => $unclear ? SlotState::Unclear : $state, 'value' => $change->value, 'previous' => $frozen ? $old['value'] : null, 'frozenAfter' => null];
        } elseif ($change === null && $questions !== [] && ! $frozen) {
            $new = ['state' => SlotState::Unclear, 'frozenAfter' => null] + $old;
        }
    }

    if ($new['state'] === SlotState::Candidate && $changes === [] && $questions === []) {
        $new = ['state' => SlotState::Frozen, 'frozenAfter' => $segments[count($segments) - 1]->id] + $new;
    }

    return $new;
}

/** Doložená oprava nastaví hodnotu ze `zmeny` a předchozí hodnotu ztuhlého slotu. */
function expectedCorrected(Slot $old, Slot $new, Delta $delta): bool
{
    return $new->value == entriesFor($delta->changes, $old->key)[0]->value && $new->previousValue == $old->value;
}

test('stabilizátor odpovídá stínovému modelu a ztuhlý slot změní jen doložená oprava', function () {
    $frozenChanges = $provenCorrections = $freezes = 0;

    for ($seed = 1; $seed <= 300; $seed++) {
        $random = new Randomizer(new Mt19937($seed));
        $run = new DictationRun;
        $shadow = array_fill_keys(PROPERTY_SLOTS, shadowEmpty());

        for ($window = 1; $window <= 12; $window++) {
            if ($random->getInt(0, 19) === 0) {
                $run->lock($locked = PROPERTY_SLOTS[$random->getInt(0, count(PROPERTY_SLOTS) - 1)]);
                $shadow[$locked]['state'] = SlotState::Locked;
            }

            $before = $run->block();
            $delta = randomDelta($random, $run);
            $after = $run->apply($delta)->block;

            foreach (PROPERTY_SLOTS as $slot) {
                $old = $before->slot($slot);
                $new = $after->slot($slot);
                $expected = shadowSlot($shadow[$slot], $slot, $delta, $run->segments());
                $case = "seed {$seed}, okno {$window}, slot {$slot}";
                $freezes += (int) ($expected['state'] === SlotState::Frozen && $shadow[$slot]['state'] !== SlotState::Frozen);

                expect($new->state)->toBe($expected['state'], "{$case}: stav (ztuhnutí) nesedí se stínovým modelem")
                    ->and($new->frozenAfter)->toBe($expected['frozenAfter'], "{$case}: ztuhnutí za jiným segmentem než ve stínovém modelu")
                    ->and([$new->value, $new->previousValue])->toEqual([$expected['value'], $expected['previous']], "{$case}: hodnota nesedí se stínovým modelem")
                    ->and($new->state === SlotState::Frozen && $new->value === null)->toBeFalse("{$case}: ztuhl prázdný slot");

                if ($old->state === SlotState::Locked) {
                    expect($new)->toEqual($old, "{$case}: změnil zamčený slot");
                }

                if ($shadow[$slot]['state'] === SlotState::Frozen) {
                    $proven = provesCorrection($delta, $slot, (string) $shadow[$slot]['frozenAfter'], $run->segments());
                    $changed = $new != $old;
                    $frozenChanges += (int) $changed;
                    $provenCorrections += (int) $proven;

                    expect(! $changed || $proven)->toBeTrue("{$case}: změnil ztuhlý slot bez doložené opravy")
                        ->and(! $proven || expectedCorrected($old, $new, $delta))->toBeTrue("{$case}: doložená oprava slot nezměnila");
                }

                $shadow[$slot] = $expected;
            }
        }
    }

    // Generátor musí všechny větve opravdu projít, jinak property nic netvrdí.
    expect($frozenChanges)->toBeGreaterThan(20)->and($provenCorrections)->toBeGreaterThan(20)->and($freezes)->toBeGreaterThan(200);
});
