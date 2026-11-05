<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Dictation\Corrections\CorrectionHold;
use App\Domain\Dictation\Corrections\OpenCorrection;
use Tests\TestCase;

/*
 * Změny slotů jmenovaných v nejasné opravě do stabilizátoru nejdou (#268, rozhodnutí manažera
 * k PR #466): hodnota zůstane jako návrh v možnostech a klíče řádků patří bloku.
 */

uses(TestCase::class);

/**
 * @param  list<AmbiguousCorrection>  $ambiguous
 * @return array{Delta, list<OpenCorrection>}
 */
function correctionHeld(Delta $delta, array $ambiguous, ?Block $block = null): array
{
    $transcript = new Transcript([new TranscriptSegment('s1', 'ne, tři metry')]);

    return app(CorrectionHold::class)->apply(new WindowOutput($delta, [], '', $ambiguous), $block ?? new Block([], [], 'invoice'), $transcript);
}

/** @param  non-empty-list<string>  $slots */
function namedCorrection(array $slots): AmbiguousCorrection
{
    return new AmbiguousCorrection($slots, 's1', 0, 7);
}

function heldNumber(int $number): SlotValue
{
    return new SlotValue(['kind' => 'number', 'value' => $number]);
}

it('bez nejasné opravy deltu nemění', function () {
    $delta = new Delta('invoice', [SlotChange::set('who', new SlotValue(['kind' => 'new_person', 'said' => 'Novák']))]);

    expect(correctionHeld($delta, []))->toBe([$delta, []]);
});

it('změnu jmenovaného slotu zadrží jako návrh a ostatní změny pustí', function () {
    $who = new SlotValue(['kind' => 'new_person', 'said' => 'Novák']);
    $delta = new Delta('appointment', [SlotChange::set('who', $who), SlotChange::set('about', new SlotValue(['kind' => 'text', 'said' => 'koupelna']))]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection(['who', 'time'])], new Block([], [], 'appointment'));

    expect(array_map(fn (SlotChange $change) => $change->slot, $held->changes))->toBe(['about'])
        ->and($correction->options)->toEqual([['slot' => 'who', 'value' => $who->data], ['slot' => 'time', 'value' => null]]);
});

it('klíče new_rows přeloží na row_id, hodnoty zadrží a řádky nechá vzniknout', function () {
    $delta = new Delta('invoice', [], [], [], [new NewRow('t1', ['quantity' => heldNumber(2), 'unit' => new SlotValue(['kind' => 'unit', 'said' => 'metr'])]), new NewRow('t2', ['quantity' => heldNumber(3)])]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection([RowSlot::newRowKey('t1', 'quantity'), RowSlot::newRowKey('t2', 'quantity')])]);

    expect($correction->slots)->toBe([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')])
        ->and($correction->options)->toEqual([
            ['slot' => RowSlot::key('r1', 'quantity'), 'value' => heldNumber(2)->data],
            ['slot' => RowSlot::key('r2', 'quantity'), 'value' => heldNumber(3)->data],
        ])
        ->and(array_map(fn (NewRow $row) => array_keys($row->values), $held->newRows))->toBe([['unit'], []]);
});

it('řádek, který blok nemá, oprava nejmenuje', function () {
    $block = new Block([], ['r1'], 'invoice');

    [, [$correction]] = correctionHeld(new Delta('invoice'), [namedCorrection([RowSlot::key('r9', 'quantity'), RowSlot::key('r1', 'quantity'), RowSlot::newRowKey('t9', 'quantity')])], $block);

    expect($correction->slots)->toBe([RowSlot::key('r1', 'quantity')]);
});

it('oprava jen s řádky mimo blok otevřená nezůstane', function () {
    $delta = new Delta('invoice', [SlotChange::set('who', new SlotValue(['kind' => 'new_person', 'said' => 'Novák']))]);

    expect(correctionHeld($delta, [namedCorrection([RowSlot::key('r9', 'quantity')])]))->toBe([$delta, []]);
});

it('hodnota druhu, který slot nebere, návrhem není', function () {
    $delta = new Delta('appointment', [SlotChange::set('about', heldNumber(3))]);

    [, [$correction]] = correctionHeld($delta, [namedCorrection(['about', 'who'])], new Block([], [], 'appointment'));

    expect($correction->options[0])->toBe(['slot' => 'about', 'value' => null]);
});
