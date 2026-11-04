<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use Tests\Support\Crystallization\DictationRun;
use Tests\TestCase;

/*
 * Šev 4 (ADR 0042, návrh §3.3): deterministická pravidla nad strukturovanou hodnotou pilotních
 * modulů, přes stabilizátor nad posloupností změn. Okno běží 3. 11. 2026 v 10:30 v Praze
 * ({@see DictationRun::context()}); text přepisu pravidla nečtou.
 */

uses(TestCase::class);

/** Okno s jednou změnou slotu `$slot` druhu `$kind`; vrátí slot po okně. */
function afterWindow(string $kind, string $slot, SlotValue $value): Slot
{
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('zítra ve tři u Nováka');
    $run->apply(new Delta($kind, [SlotChange::set($slot, $value)]));

    return $run->block()->slot($slot);
}

function timeValue(string $day, string $time): SlotValue
{
    return new SlotValue(['kind' => 'time', 'day' => $day, 'time' => $time, 'appointment_kind' => 'work']);
}

function quantityValue(int|float $value): SlotValue
{
    return new SlotValue(['kind' => 'number', 'value' => $value]);
}

test('čas termínu 0:00–5:59 je nejasný s možnostmi v noci a odpoledne', function (string $time, string $question, string $afternoon) {
    $slot = afterWindow('appointment', 'time', timeValue('2026-11-04', $time));

    expect($slot->state)->toBe(SlotState::Unclear)
        ->and($slot->value)->toEqual(timeValue('2026-11-04', $time))
        ->and($slot->question?->text)->toBe($question)
        ->and($slot->question?->options)->toEqual([timeValue('2026-11-04', $time), timeValue('2026-11-04', $afternoon)]);
})->with([
    'půlnoc' => ['00:00', 'Myslíš 0:00 v noci, nebo 12:00?', '12:00'],
    'tři ráno' => ['03:00', 'Myslíš 3:00 v noci, nebo 15:00?', '15:00'],
    'poslední noční minuta' => ['05:59', 'Myslíš 5:59 v noci, nebo 17:59?', '17:59'],
]);

test('čas termínu od 6:00 v budoucnu je kandidát', function (string $day, string $time) {
    expect(afterWindow('appointment', 'time', timeValue($day, $time))->state)->toBe(SlotState::Candidate);
})->with([
    'šest ráno zítra' => ['2026-11-04', '06:00'],
    'dnes za chvíli' => ['2026-11-03', '10:31'],
    'konec dne' => ['2026-11-03', '23:59'],
]);

test('čas termínu v minulosti je nejasný; minulost se počítá v pásmu firmy', function (string $day, string $time) {
    $slot = afterWindow('appointment', 'time', timeValue($day, $time));

    expect($slot->state)->toBe(SlotState::Unclear)
        ->and($slot->question?->text)->toEndWith('je už pryč. Na kdy to mám dát?');
})->with([
    // 10:00 v Praze je 9:00 UTC, tedy před oknem (9:30 UTC), i když 10:00 UTC by bylo po něm.
    'dnes ráno v čase firmy' => ['2026-11-03', '10:00'],
    'včera' => ['2026-11-02', '14:00'],
]);

test('otázka na čas v minulosti říká den i čas česky', function () {
    expect(afterWindow('appointment', 'time', timeValue('2026-11-02', '14:00'))->question?->text)
        ->toBe('Pondělí 2. 11. v 14:00 je už pryč. Na kdy to mám dát?');
});

test('den nebo čas, který nejde přečíst, je nejasný', function (string $day, string $time) {
    $slot = afterWindow('appointment', 'time', timeValue($day, $time));

    expect($slot->state)->toBe(SlotState::Unclear)
        ->and($slot->question?->text)->toBe('Na kdy přesně to mám dát?');
})->with([
    'den slovem' => ['zítra', '15:00'],
    'neexistující den' => ['2026-02-30', '15:00'],
    'čas bez minut' => ['2026-11-04', '15'],
]);

test('množství ≤ 0 je nejasné v položce i v řádku faktury', function (int|float $value, string $question) {
    $item = afterWindow('item', 'quantity', quantityValue($value));

    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('dvě hodiny práce');
    $run->apply(new Delta('invoice', newRows: [new NewRow('t1', ['quantity' => quantityValue($value)])]));
    $row = $run->block()->slot(RowSlot::key('r1', 'quantity'));

    expect([$item->state, $row->state])->toBe([SlotState::Unclear, SlotState::Unclear])
        ->and([$item->question?->text, $row->question?->text])->toBe([$question, $question]);
})->with([
    'nula' => [0, 'Množství mi vyšlo 0. Kolik to má být?'],
    'záporné' => [-2, 'Množství mi vyšlo -2. Kolik to má být?'],
    'záporné desetinné' => [-0.5, 'Množství mi vyšlo -0,5. Kolik to má být?'],
]);

test('kladné množství je kandidát v položce i v řádku faktury', function (int|float $value) {
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('dvě hodiny práce');
    $run->apply(new Delta('invoice', newRows: [new NewRow('t1', ['quantity' => quantityValue($value)])]));

    expect(afterWindow('item', 'quantity', quantityValue($value))->state)->toBe(SlotState::Candidate)
        ->and($run->block()->slot(RowSlot::key('r1', 'quantity'))->state)->toBe(SlotState::Candidate);
})->with(['tisícina' => [0.001], 'dvě' => [2]]);

test('pravidla patří jen svým polím: množství a čas jinde nejsou nejasné', function () {
    expect(afterWindow('item', 'price', new SlotValue(['kind' => 'price', 'amount' => 0, 'relation' => 'per_unit']))->state)->toBe(SlotState::Candidate)
        ->and(afterWindow('appointment', 'who', new SlotValue(['kind' => 'person', 'person_id' => '', 'said' => 'Novák']))->state)->toBe(SlotState::Candidate);
});
