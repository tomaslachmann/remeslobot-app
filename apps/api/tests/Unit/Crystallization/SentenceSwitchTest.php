<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;
use Tests\TestCase;

/*
 * Šev 4: přepnutí druhu věty (návrh §3.2). Když model vrátí jiný druh, kód od dalšího okna
 * přepne schéma, společné sloty i jejich stav si ponechá a sloty nového druhu začínají jako
 * kandidáti. Hotový blok převede modul druhu věty na obsah návrhu.
 */

uses(TestCase::class);

const SWITCH_NOVAK = ['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák'];

function pilotRun(): DictationRun
{
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('Novákovi faktura');

    return $run;
}

test('jiný druh věty přepne schéma od dalšího okna; společný slot i jeho stav zůstanou', function () {
    $run = pilotRun();
    $run->apply(new Delta('invoice', [SlotChange::set('who', new SlotValue(SWITCH_NOVAK))], newRows: [
        new NewRow('t1', ['quantity' => new SlotValue(['kind' => 'number', 'value' => 2])]),
    ]));
    $run->segment('vlastně ne, termín');
    $run->apply(new Delta('invoice'));
    $frozen = $run->block()->slot('who');

    $run->segment('zítra v deset');
    $time = new SlotValue(['kind' => 'time', 'day' => '2026-11-04', 'time' => '10:00', 'appointment_kind' => 'work']);
    $result = $run->apply(new Delta('appointment', [SlotChange::set('time', $time)]));
    $block = $result->block;

    expect($frozen->state)->toBe(SlotState::Frozen)
        ->and($block->sentenceKind)->toBe('appointment')
        ->and(app(WindowSchemas::class)->next($block)->name)->toBe('AppointmentDelta')
        ->and($block->slot('who'))->toEqual($frozen)
        ->and($block->slot('time')->state)->toBe(SlotState::Candidate)
        // Řádky termín nemá: sloty v nich zmizí, `row_id` se ale neopakuje.
        ->and($block->slot(RowSlot::key('r1', 'quantity'))->state)->toBe(SlotState::Empty)
        ->and(array_map(fn ($slot) => $slot->key, $block->slots()))->toBe(['who', 'time'])
        ->and($block->rows())->toBe(['r1'])
        ->and($result->discarded)->toBe([]);
});

test('položka ke slotu, který druh věty nemá, se zahodí jako unknown_slot', function () {
    $run = pilotRun();
    $result = $run->apply(new Delta('appointment', [
        SlotChange::set('who', new SlotValue(SWITCH_NOVAK)),
        SlotChange::set('quantity', new SlotValue(['kind' => 'number', 'value' => 2])),
    ]));

    expect(DictationRun::reasons($result->discarded))->toBe(['quantity:unknown_slot'])
        ->and($result->block->slot('quantity')->state)->toBe(SlotState::Empty)
        ->and($result->block->slot('who')->state)->toBe(SlotState::Candidate);
});

test('jádro přepíná podle slotů modulu, ne podle jména druhu: sloty, které nový druh nemá, zmizí', function () {
    $run = new DictationRun(new FakeSentenceKind('other', ['kdo']));
    $run->window(['kdo' => 'Novák', 'cena' => '350']);
    $run->window(['mnozstvi' => '2']);

    $switched = $run->window(kind: 'other')->block;

    expect($run->block()->sentenceKind)->toBe('other')
        ->and($switched->slot('kdo')->state)->toBe(SlotState::Frozen)
        ->and($switched->slot('cena')->state)->toBe(SlotState::Empty)
        ->and($switched->slot('mnozstvi')->state)->toBe(SlotState::Empty);
});

test('hotový blok převede modul druhu věty na obsah návrhu', function () {
    $run = pilotRun();
    $vinyl = ['kind' => 'item', 'item_id' => 'i1', 'said_name' => 'vinyl'];
    $twenty = ['kind' => 'number', 'value' => 20];
    $run->apply(new Delta('invoice', [SlotChange::set('who', new SlotValue(SWITCH_NOVAK))], newRows: [
        new NewRow('t1', ['item' => new SlotValue($vinyl), 'quantity' => new SlotValue($twenty)]),
    ]));

    $proposal = app(SentenceKinds::class)->get('invoice')->proposal($run->block());

    expect($proposal->sentenceKind)->toBe('invoice')
        ->and($proposal->content)->toBe([
            'who' => SWITCH_NOVAK,
            'lines' => [['row_id' => 'r1', 'item' => $vinyl, 'quantity' => $twenty, 'unit' => null, 'price' => null]],
        ]);
});

test('termín a položka dají do návrhu svoje sloty', function (string $kind, array $content) {
    $run = pilotRun();
    $run->apply(new Delta($kind, [SlotChange::set('who', new SlotValue(SWITCH_NOVAK))]));

    expect(app(SentenceKinds::class)->get($kind)->proposal($run->block())->content)->toBe($content);
})->with([
    'termín' => ['appointment', ['who' => SWITCH_NOVAK, 'time' => null]],
    'položka' => ['item', ['who' => SWITCH_NOVAK, 'item' => null, 'quantity' => null, 'unit' => null, 'price' => null]],
]);
