<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;

/*
 * Řádky bloku (ADR 0042, M2): `row_id` přiděluje blok, model ho od dalšího okna jen vrací.
 * Změna, oprava i nejasnost slotu v řádku, který blok nezná, se zahodí.
 */

test('nový řádek dostane row_id od bloku a jeho hodnoty jsou kandidáti', function () {
    $run = new DictationRun;
    $run->window(rows: [['mnozstvi' => '2', 'polozka' => 'vinyl'], ['mnozstvi' => '3']]);

    expect($run->block()->rows())->toBe(['r1', 'r2'])
        ->and($run->block()->slot(RowSlot::key('r1', 'mnozstvi'))->value)->toEqual(DictationRun::value('2'))
        ->and($run->block()->slot(RowSlot::key('r1', 'polozka'))->state)->toBe(SlotState::Candidate)
        ->and($run->block()->slot(RowSlot::key('r2', 'mnozstvi'))->value)->toEqual(DictationRun::value('3'));
});

test('hodnoty nového řádku jdou přes pravidla modulu', function () {
    $run = new DictationRun;
    $run->window(rows: [['mnozstvi' => FakeSentenceKind::IMPLAUSIBLE]]);

    expect($run->block()->slot(RowSlot::key('r1', 'mnozstvi'))->state)->toBe(SlotState::Unclear);
});

test('řádek z dřívějšího okna jde změnit a ztuhne jako každý slot', function () {
    $run = new DictationRun;
    $run->window(rows: [['mnozstvi' => '2']]);
    $run->window([RowSlot::key('r1', 'mnozstvi') => '4']);
    $run->window(rows: [['mnozstvi' => '1']]);

    expect($run->block()->slot(RowSlot::key('r1', 'mnozstvi'))->state)->toBe(SlotState::Frozen)
        ->and($run->block()->slot(RowSlot::key('r1', 'mnozstvi'))->value)->toEqual(DictationRun::value('4'))
        ->and($run->block()->rows())->toBe(['r1', 'r2']);
});

test('změna s neexistujícím row_id se zahodí a slot nevznikne', function (string $key) {
    $run = new DictationRun;
    $run->window(rows: [['mnozstvi' => '2']]);
    $result = $run->window([$key => '5']);

    expect(DictationRun::reasons($result->discarded))->toBe([$key.':unknown_row'])
        ->and(array_map(fn ($slot) => $slot->key, $run->block()->slots()))->toBe([RowSlot::key('r1', 'mnozstvi')]);
})->with([
    'neznámý řádek' => [RowSlot::key('r9', 'mnozstvi')],
    'poškozený klíč řádku' => ['rows[r1'],
]);

test('oprava a nejasnost slotu v neznámém řádku se zahodí', function () {
    $run = new DictationRun;
    $run->segment('dvě hodiny');
    $key = RowSlot::key('r1', 'mnozstvi');
    $result = $run->apply(new Delta(FakeSentenceKind::NAME, [], [new SlotCorrection($key, 's1', 0, 3)], [new SlotQuestion($key, 'Kolik?')]));

    expect(DictationRun::reasons($result->discarded))->toBe([$key.':unknown_row'])
        ->and($run->block()->slots())->toBe([]);
});

test('slot mimo řádky blok drží vždy', function () {
    expect((new Block)->canHold('kdo'))->toBeTrue()
        ->and((new Block)->canHold(RowSlot::key('r1', 'mnozstvi')))->toBeFalse()
        ->and((new Block)->withRow('r1')->canHold(RowSlot::key('r1', 'mnozstvi')))->toBeTrue();
});

test('row_id se v bloku neopakuje', function () {
    (new Block)->withRow('r1')->withRow('r1');
})->throws(InvalidArgumentException::class, 'Řádek r1 v bloku už je.');

test('řádky přežijí změnu i zamčení slotu', function () {
    $run = new DictationRun;
    $run->window(rows: [['mnozstvi' => '2']]);
    $run->lock('kdo');

    expect($run->block()->rows())->toBe(['r1']);
});
