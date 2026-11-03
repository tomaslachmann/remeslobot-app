<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;

/*
 * Property test stabilizátoru (návrh §6.2): nad náhodnými posloupnostmi oken se ztuhlý slot
 * změní jen s `opravy`, jejichž segment přišel po ztuhnutí, rozsah je uvnitř segmentu a nová
 * hodnota je ve `zmeny`. Generátor míchá platné i neplatné opravy, rozpory, nejasnosti,
 * mazání a zamčení. Seed je v chybové zprávě, případ jde zopakovat.
 */

const PROPERTY_SLOTS = ['kdo', 'mnozstvi', 'cena'];

// Texty segmentů bez okrajových a dvojitých mezer: normalizace je na nich identita.
const PROPERTY_TEXTS = ['dvě hodiny', 'ne počkej, tři', 'Novák', 'a pak ještě baterie za čtrnáct set'];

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
                $changes[] = $random->getInt(0, 4) === 0 ? SlotChange::clear($slot) : SlotChange::set($slot, DictationRun::value((string) $random->getInt(1, 5)));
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
 * Oracle nezávislý na stabilizátoru: má delta pro slot jedinou změnu a jedinou opravu,
 * jejíž segment přišel po `$afterSegment` a rozsah cituje víc než mezery uvnitř segmentu?
 *
 * @param  list<TranscriptSegment>  $segments
 */
function provesCorrection(Delta $delta, string $slot, string $afterSegment, array $segments): bool
{
    $forSlot = fn (array $entries) => array_values(array_filter($entries, fn (SlotChange|SlotCorrection|SlotQuestion $entry) => $entry->slot === $slot));
    $corrections = $forSlot($delta->corrections);

    if (count($forSlot($delta->changes)) !== 1 || count($corrections) !== 1 || count($forSlot($delta->questions)) > 1) {
        return false;
    }

    $ids = array_map(fn (TranscriptSegment $segment) => $segment->id, $segments);
    $position = array_search($corrections[0]->segmentId, $ids, true);
    $correction = $corrections[0];

    if ($position === false || $position <= array_search($afterSegment, $ids, true)) {
        return false;
    }

    $text = $segments[$position]->text;

    return $correction->from >= 0 && $correction->to > $correction->from && $correction->to <= mb_strlen($text)
        && trim(mb_substr($text, $correction->from, $correction->to - $correction->from)) !== '';
}

test('ztuhlý slot se změní jen doloženou opravou a zamčený nikdy', function () {
    $frozenChanges = $provenCorrections = 0;

    for ($seed = 1; $seed <= 300; $seed++) {
        $random = new Randomizer(new Mt19937($seed));
        $run = new DictationRun;

        for ($window = 1; $window <= 12; $window++) {
            if ($random->getInt(0, 19) === 0) {
                $run->lock(PROPERTY_SLOTS[$random->getInt(0, count(PROPERTY_SLOTS) - 1)]);
            }

            $before = $run->block();
            $delta = randomDelta($random, $run);
            $after = $run->apply($delta)->block;

            foreach (PROPERTY_SLOTS as $slot) {
                $old = $before->slot($slot);
                $new = $after->slot($slot);
                $case = "seed {$seed}, okno {$window}, slot {$slot}";

                expect($new->state === SlotState::Frozen && $new->value === null)->toBeFalse("{$case}: ztuhl prázdný slot");

                if ($old->state === SlotState::Locked) {
                    expect($new)->toEqual($old, "{$case}: změnil zamčený slot");
                }

                if ($old->state !== SlotState::Frozen || $old->frozenAfter === null) {
                    continue;
                }

                $proven = provesCorrection($delta, $slot, $old->frozenAfter, $run->segments());
                $changed = $new != $old;
                $frozenChanges += (int) $changed;
                $provenCorrections += (int) $proven;

                expect(! $changed || $proven)->toBeTrue("{$case}: změnil ztuhlý slot bez doložené opravy")
                    ->and(! $proven || expectedCorrected($old, $new, $delta))->toBeTrue("{$case}: doložená oprava slot nezměnila");
            }
        }
    }

    // Generátor musí obě větve opravdu projít, jinak property nic netvrdí.
    expect($frozenChanges)->toBeGreaterThan(20)->and($provenCorrections)->toBeGreaterThan(20);
});

/** Doložená oprava nastaví hodnotu ze `zmeny` a předchozí hodnotu ztuhlého slotu. */
function expectedCorrected(Slot $old, Slot $new, Delta $delta): bool
{
    $change = array_values(array_filter($delta->changes, fn (SlotChange $change) => $change->slot === $old->key))[0];

    return $new->value == $change->value && $new->previousValue == $old->value;
}
