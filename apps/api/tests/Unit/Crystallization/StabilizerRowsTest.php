<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;

/*
 * Řádky bloku (ADR 0042, M2): `row_id` přiděluje blok, model ho od dalšího okna jen vrací.
 * Ve stejném okně model na nový řádek odkazuje jeho `tmp_id`. Změna, oprava i nejasnost slotu
 * v řádku, který blok před oknem neznal, se zahodí.
 */

test('nový řádek dostane row_id od bloku a jeho hodnoty jsou kandidáti', function () {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => '2', 'item' => 'vinyl'], 't2' => ['quantity' => '3']]);

    expect($run->block()->rows())->toBe(['r1', 'r2'])
        ->and($run->block()->slot(RowSlot::key('r1', 'quantity'))->value)->toEqual(DictationRun::value('2'))
        ->and($run->block()->slot(RowSlot::key('r1', 'item'))->state)->toBe(SlotState::Candidate)
        ->and($run->block()->slot(RowSlot::key('r2', 'quantity'))->value)->toEqual(DictationRun::value('3'));
});

test('hodnoty nového řádku jdou přes pravidla modulu', function () {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => FakeSentenceKind::IMPLAUSIBLE]]);

    expect($run->block()->slot(RowSlot::key('r1', 'quantity'))->state)->toBe(SlotState::Unclear);
});

test('řádek z dřívějšího okna jde změnit a ztuhne jako každý slot', function () {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => '2']]);
    $run->window([RowSlot::key('r1', 'quantity') => '4']);
    $run->window(rows: ['t1' => ['quantity' => '1']]);

    expect($run->block()->slot(RowSlot::key('r1', 'quantity'))->state)->toBe(SlotState::Frozen)
        ->and($run->block()->slot(RowSlot::key('r1', 'quantity'))->value)->toEqual(DictationRun::value('4'))
        ->and($run->block()->rows())->toBe(['r1', 'r2']);
});

test('změna s neexistujícím row_id se zahodí a slot nevznikne', function (string $key) {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => '2']]);
    $result = $run->window([$key => '5']);

    expect(DictationRun::reasons($result->discarded))->toBe([$key.':unknown_row'])
        ->and(array_map(fn ($slot) => $slot->key, $run->block()->slots()))->toBe([RowSlot::key('r1', 'quantity')]);
})->with([
    'neznámý řádek' => [RowSlot::key('r9', 'quantity')],
    'poškozený klíč řádku' => ['rows[r1'],
    'klíč řádku bez pole' => ['rows[r1].'],
    'tmp_id platí jen v okně, kde řádek vznikl' => [RowSlot::newRowKey('t1', 'quantity')],
]);

test('oprava a nejasnost slotu v neznámém řádku se zahodí', function () {
    $run = new DictationRun;
    $run->segment('dvě hodiny');
    $key = RowSlot::key('r1', 'quantity');
    $result = $run->apply(new Delta(FakeSentenceKind::NAME, [], [new SlotCorrection($key, 's1', 0, 3)], [new SlotQuestion($key, 'Kolik?')]));

    expect(DictationRun::reasons($result->discarded))->toBe([$key.':unknown_row'])
        ->and($run->block()->slots())->toBe([]);
});

test('slot mimo řádky blok drží vždy', function () {
    expect((new Block)->canHold('who'))->toBeTrue()
        ->and((new Block)->canHold(RowSlot::key('r1', 'quantity')))->toBeFalse()
        ->and((new Block)->withRow('r1')->canHold(RowSlot::key('r1', 'quantity')))->toBeTrue();
});

test('row_id se v bloku neopakuje', function () {
    (new Block)->withRow('r1')->withRow('r1');
})->throws(InvalidArgumentException::class, 'Řádek r1 v bloku už je.');

test('řádky přežijí změnu i zamčení slotu', function () {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => '2']]);
    $run->lock('who');

    expect($run->block()->rows())->toBe(['r1']);
});

test('slot v řádku, který vzniká až v tomto okně, se zahodí jako unknown_row', function () {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => '2']]);
    $result = $run->window(
        [RowSlot::key('r2', 'item') => 'vinyl'],
        questions: [RowSlot::key('r2', 'quantity') => 'Dvě, nebo tři?'],
        rows: ['t1' => ['quantity' => '3']],
    );

    expect(DictationRun::reasons($result->discarded))->toBe([RowSlot::key('r2', 'item').':unknown_row', RowSlot::key('r2', 'quantity').':unknown_row'])
        ->and($run->block()->rows())->toBe(['r1', 'r2'])
        ->and($run->block()->slot(RowSlot::key('r2', 'item'))->state)->toBe(SlotState::Empty)
        ->and($run->block()->slot(RowSlot::key('r2', 'quantity'))->state)->toBe(SlotState::Candidate);
});

test('nejasnost a změna nového řádku přes tmp_id ve stejném okně patří přidělenému row_id', function () {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => '2']]);
    $result = $run->window(
        [RowSlot::newRowKey('t7', 'item') => 'vinyl'],
        questions: [RowSlot::newRowKey('t7', 'quantity') => 'Dvě, nebo tři?'],
        rows: ['t7' => ['quantity' => '2']],
    );
    $quantity = $run->block()->slot(RowSlot::key('r2', 'quantity'));

    expect($result->discarded)->toBe([])
        ->and($quantity->state)->toBe(SlotState::Unclear)
        ->and($quantity->value)->toEqual(DictationRun::value('2'))
        ->and(array_map(fn (SlotQuestion $question) => $question->slot, $run->block()->questions($run->kind->slots())))->toBe([RowSlot::key('r2', 'quantity')])
        ->and($run->block()->slot(RowSlot::key('r2', 'item'))->value)->toEqual(DictationRun::value('vinyl'));
});

test('odkaz přes tmp_id při víc nových řádcích v okně patří řádku s tímto tmp_id', function () {
    $run = new DictationRun;
    $run->window(rows: ['t1' => ['quantity' => '1']]);
    $result = $run->window(
        questions: [RowSlot::newRowKey('t2', 'quantity') => 'Tři, nebo čtyři?'],
        rows: ['t1' => ['quantity' => '2'], 't2' => ['quantity' => '3']],
    );
    $second = $run->block()->slot(RowSlot::key('r3', 'quantity'));

    expect($result->discarded)->toBe([])
        ->and($run->block()->rows())->toBe(['r1', 'r2', 'r3'])
        ->and($second->state)->toBe(SlotState::Unclear)
        ->and($second->value)->toEqual(DictationRun::value('3'))
        ->and(array_map(fn (SlotQuestion $question) => $question->slot, $run->block()->questions($run->kind->slots())))->toBe([RowSlot::key('r3', 'quantity')])
        ->and($run->block()->slot(RowSlot::key('r2', 'quantity'))->state)->toBe(SlotState::Candidate)
        ->and($run->block()->slot(RowSlot::key('r2', 'quantity'))->value)->toEqual(DictationRun::value('2'));
});

test('oprava přes tmp_id se přeloží na row_id a bez změny se zahodí', function () {
    $run = new DictationRun;
    $run->segment('dvě hodiny');
    $result = $run->apply(new Delta(FakeSentenceKind::NAME, [], [new SlotCorrection(RowSlot::newRowKey('t1', 'quantity'), 's1', 0, 3)], [], [new NewRow('t1')]));

    expect(DictationRun::reasons($result->discarded))->toBe([RowSlot::key('r1', 'quantity').':correction_without_change']);
});

test('hodnota nového řádku a změna téhož pole přes tmp_id jsou rozpor', function () {
    $run = new DictationRun;
    $result = $run->window([RowSlot::newRowKey('t1', 'quantity') => '3'], rows: ['t1' => ['quantity' => '2']]);

    expect(DictationRun::reasons($result->discarded))->toBe([RowSlot::key('r1', 'quantity').':conflicting_entries'])
        ->and($run->block()->slot(RowSlot::key('r1', 'quantity'))->state)->toBe(SlotState::Empty);
});

test('neznámý tmp_id se zahodí a žádný další řádek nevznikne', function (string $key) {
    $run = new DictationRun;
    $result = $run->window([$key => '5'], questions: [$key => 'Kolik?'], rows: ['t1' => ['quantity' => '2']]);

    expect(DictationRun::reasons($result->discarded))->toBe([$key.':unknown_row'])
        ->and($run->block()->rows())->toBe(['r1'])
        ->and(array_map(fn ($slot) => $slot->key, $run->block()->slots()))->toBe([RowSlot::key('r1', 'quantity')]);
})->with([
    'tmp_id, který okno nemá' => [RowSlot::newRowKey('t9', 'quantity')],
    'poškozený klíč nového řádku' => ['new_rows[t1'],
    'klíč nového řádku bez pole' => ['new_rows[t1].'],
]);

test('tmp_id víc nových řádků je nejednoznačný a odkaz na něj se zahodí', function () {
    $run = new DictationRun;
    $run->segment('dvě a tři metry');
    $key = RowSlot::newRowKey('t1', 'item');
    $rows = [new NewRow('t1', ['quantity' => DictationRun::value('2')]), new NewRow('t1', ['quantity' => DictationRun::value('3')])];
    $result = $run->apply(new Delta(FakeSentenceKind::NAME, [SlotChange::set($key, DictationRun::value('vinyl'))], [], [], $rows));

    expect(DictationRun::reasons($result->discarded))->toBe([$key.':duplicate_tmp_id'])
        ->and($run->block()->rows())->toBe(['r1', 'r2'])
        ->and($run->block()->slot(RowSlot::key('r2', 'quantity'))->value)->toEqual(DictationRun::value('3'));
});

test('nový řádek bez tmp_id nevznikne', function () {
    new NewRow('');
})->throws(InvalidArgumentException::class, 'Nový řádek nemá tmp_id.');

test('klíč slotu v řádku čte jen strukturovaný identifikátor', function () {
    expect(RowSlot::rowId(RowSlot::key('r1', 'quantity')))->toBe('r1')
        ->and(RowSlot::rowId('rows[r1].'))->toBe('')
        ->and(RowSlot::rowId('who'))->toBeNull()
        ->and(RowSlot::tmpId(RowSlot::newRowKey('t1', 'quantity')))->toBe('t1')
        ->and(RowSlot::tmpId('new_rows[t1].'))->toBe('')
        ->and(RowSlot::tmpId(RowSlot::key('r1', 'quantity')))->toBeNull()
        ->and(RowSlot::inRow(RowSlot::newRowKey('t1', 'quantity'), 'r3'))->toBe(RowSlot::key('r3', 'quantity'));
});
