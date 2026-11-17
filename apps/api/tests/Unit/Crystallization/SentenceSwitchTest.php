<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;
use Tests\TestCase;

/*
 * Šev 4: přepnutí druhu věty (návrh §3.2). Když model vrátí jiný druh, kód od dalšího okna
 * přepne schéma. Blok si ponechá všechny sloty i jejich stav (i zamčené); co z nich platí,
 * určí druh. Modul druhu věty vezme z hotového bloku obsah svého druhu, ze kterého skládá návrh.
 */

uses(TestCase::class);

const SWITCH_NOVAK = ['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák'];

const SWITCH_VINYL = ['kind' => 'item', 'item_id' => 'i1', 'said_name' => 'vinyl'];

const SWITCH_TWO = ['kind' => 'number', 'value' => 2];

function pilotRun(): DictationRun
{
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('Novákovi faktura');

    return $run;
}

/** Faktura Novákovi s řádkem r1 (vinyl, 2) po jednom okně. */
function invoiceRun(): DictationRun
{
    $run = pilotRun();
    $run->apply(new Delta('invoice', [SlotChange::set('who', new SlotValue(SWITCH_NOVAK))], newRows: [
        new NewRow('t1', ['item' => new SlotValue(SWITCH_VINYL), 'quantity' => new SlotValue(SWITCH_TWO)]),
    ]));

    return $run;
}

/** Co z bloku platí pro pilotní druh věty `$kind` (obsah, ze kterého modul skládá návrh). */
function contentOf(string $kind, DictationRun $run): mixed
{
    $sentence = app(SentenceKinds::class)->get($kind);

    return $sentence instanceof RuledSentence ? $sentence->content($run->block()) : null;
}

test('jiný druh věty přepne schéma od dalšího okna; společný slot i jeho stav zůstanou', function () {
    $run = invoiceRun();
    $run->segment('vlastně ne, termín');
    $run->apply(new Delta('invoice'));
    $frozen = $run->block()->slot('who');

    $run->segment('zítra v deset');
    $time = new SlotValue(['kind' => 'time', 'day' => '2026-11-04', 'time' => '10:00']);
    $result = $run->apply(new Delta('appointment', [SlotChange::set('time', $time)]));
    $block = $result->block;

    expect($frozen->state)->toBe(SlotState::Frozen)
        ->and($block->sentenceKind)->toBe('appointment')
        ->and(app(WindowSchemas::class)->next($block)->name)->toBe('AppointmentDelta')
        ->and($block->slot('who'))->toEqual($frozen)
        ->and($block->slot('time')->state)->toBe(SlotState::Candidate)
        ->and($result->discarded)->toBe([])
        // Faktura → termín ponechá komu i v obsahu termínu.
        ->and(contentOf('appointment', $run))->toBe(['who' => SWITCH_NOVAK, 'kind' => null, 'time' => $time->data, 'end' => null, 'about' => null]);
});

test('druh věty bez řádků nové řádky nezaloží: row_id nepřidělí a hodnoty zahodí jako unknown_slot', function () {
    $run = invoiceRun();
    $result = $run->apply(new Delta('appointment', newRows: [new NewRow('t1', ['quantity' => new SlotValue(SWITCH_TWO)])]));

    expect($result->block->rows())->toBe(['r1'])
        ->and(DictationRun::reasons($result->discarded))->toBe([RowSlot::newRowKey('t1', 'quantity').':unknown_slot']);

    $run->apply(new Delta('invoice'));

    // Návrat k faktuře nenechá v obsahu prázdný řádek.
    expect(contentOf('invoice', $run)['lines'])->toBe([
        ['row_id' => 'r1', 'item' => SWITCH_VINYL, 'unit' => null, 'price' => null, 'quantity' => SWITCH_TWO],
    ]);
});

test('faktura → termín → faktura vrátí hodnoty řádků i zámek', function () {
    $run = invoiceRun();
    $run->lock(RowSlot::key('r1', 'quantity'));
    $locked = $run->block()->slot(RowSlot::key('r1', 'quantity'));

    $run->apply(new Delta('appointment'));
    $back = $run->apply(new Delta('invoice', [SlotChange::set(RowSlot::key('r1', 'quantity'), new SlotValue(['kind' => 'number', 'value' => 3]))]));

    expect($locked->state)->toBe(SlotState::Locked)
        ->and($back->block->slot(RowSlot::key('r1', 'quantity')))->toEqual($locked)
        ->and(DictationRun::reasons($back->discarded))->toBe([RowSlot::key('r1', 'quantity').':locked'])
        ->and(contentOf('invoice', $run)['lines'][0]['item'])->toBe(SWITCH_VINYL);
});

test('otázky bloku jsou jen otázky slotů aktuálního druhu; po návratu k druhu se vrátí', function () {
    $run = pilotRun();
    $kinds = app(SentenceKinds::class);
    $run->apply(new Delta('appointment', [SlotChange::set('time', new SlotValue(['kind' => 'time', 'day' => '2026-11-04', 'time' => '03:00']))]));
    $asked = $run->block()->questions($kinds->get('appointment')->slots());

    $run->apply(new Delta('invoice'));
    $hidden = $run->block()->questions($kinds->get('invoice')->slots());

    $run->apply(new Delta('appointment'));

    expect(array_map(fn (SlotQuestion $question) => $question->slot, $asked))->toBe(['time'])
        ->and($hidden)->toBe([])
        ->and($run->block()->questions($kinds->get('appointment')->slots()))->toEqual($asked);
});

test('položka ke slotu, který druh věty nemá, se zahodí jako unknown_slot', function () {
    $run = pilotRun();
    $result = $run->apply(new Delta('appointment', [
        SlotChange::set('who', new SlotValue(SWITCH_NOVAK)),
        SlotChange::set('quantity', new SlotValue(SWITCH_TWO)),
    ]));

    expect(DictationRun::reasons($result->discarded))->toBe(['quantity:unknown_slot'])
        ->and($result->block->slot('quantity')->state)->toBe(SlotState::Empty)
        ->and($result->block->slot('who')->state)->toBe(SlotState::Candidate);
});

test('hodnota druhu, který slot nebere, se zahodí jako wrong_value_kind; smazání smí všude', function () {
    $run = invoiceRun();
    $price = new SlotValue(['kind' => 'price', 'amount' => 800, 'relation' => 'per_unit']);
    $result = $run->apply(new Delta(
        'invoice',
        [SlotChange::set('who', new SlotValue(SWITCH_TWO)), SlotChange::clear(RowSlot::key('r1', 'item'))],
        questions: [new SlotQuestion(RowSlot::key('r1', 'quantity'), 'Dvě, nebo osm set?', [new SlotValue(SWITCH_TWO), $price])],
        newRows: [new NewRow('t2', ['quantity' => $price])],
    ));

    expect(DictationRun::reasons($result->discarded))->toBe([
        RowSlot::key('r2', 'quantity').':wrong_value_kind',
        'who:wrong_value_kind',
        RowSlot::key('r1', 'quantity').':wrong_value_kind',
    ])
        ->and($result->block->slot('who')->value?->data)->toBe(SWITCH_NOVAK)
        ->and($result->block->slot(RowSlot::key('r1', 'item'))->value)->toBeNull()
        ->and($result->block->slot(RowSlot::key('r1', 'quantity'))->question?->options)->toEqual([new SlotValue(SWITCH_TWO)]);
});

test('jádro přepíná podle slotů modulu, ne podle jména druhu: sloty jiného druhu zůstanou mimo hru', function () {
    $run = new DictationRun(new FakeSentenceKind('other', ['who']));
    $run->window(['who' => 'Novák', 'price' => '350']);
    $run->window(['quantity' => '2']);

    $switched = $run->window(kind: 'other')->block;

    expect($switched->sentenceKind)->toBe('other')
        ->and($switched->slot('who')->state)->toBe(SlotState::Frozen)
        ->and($switched->slot('price')->state)->toBe(SlotState::Frozen)
        // Kandidát, kterého druh `other` nemá, model v okně neviděl, takže neztuhne.
        ->and($switched->slot('quantity')->state)->toBe(SlotState::Candidate)
        ->and($run->kind->proposals($switched)[0]->input)->toBe(['who' => DictationRun::value('Novák')->data, 'quantity' => DictationRun::value('2')->data, 'price' => DictationRun::value('350')->data]);
});

test('modul druhu věty vezme z hotového bloku obsah svého druhu', function () {
    expect(contentOf('invoice', invoiceRun()))->toBe([
        'who' => SWITCH_NOVAK,
        'lines' => [['row_id' => 'r1', 'item' => SWITCH_VINYL, 'unit' => null, 'price' => null, 'quantity' => SWITCH_TWO]],
    ]);
});

test('položka ceníku vezme z bloku jen řádky, termín svoje sloty', function (string $kind, array $content) {
    expect(contentOf($kind, invoiceRun()))->toBe($content);
})->with([
    'položka ceníku' => ['item', ['lines' => [['row_id' => 'r1', 'item' => SWITCH_VINYL, 'unit' => null, 'price' => null]]]],
    'termín' => ['appointment', ['who' => SWITCH_NOVAK, 'kind' => null, 'time' => null, 'end' => null, 'about' => null]],
]);

test('obsah vynechá řádek, jehož pole jsou všechna smazaná', function () {
    $run = invoiceRun();
    $run->apply(new Delta('invoice', [SlotChange::clear(RowSlot::key('r1', 'item')), SlotChange::clear(RowSlot::key('r1', 'quantity'))]));

    expect(contentOf('invoice', $run)['lines'])->toBe([]);
});
