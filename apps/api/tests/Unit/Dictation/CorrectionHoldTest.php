<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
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
 * @return array{Delta, list<OpenCorrection>, list<DiscardedEntry>}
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

    expect(correctionHeld($delta, []))->toBe([$delta, [], []]);
});

it('změnu jmenovaného slotu zadrží jako návrh a ostatní změny pustí', function () {
    $who = new SlotValue(['kind' => 'new_person', 'said' => 'Novák']);
    $delta = new Delta('appointment', [SlotChange::set('who', $who), SlotChange::set('about', new SlotValue(['kind' => 'text', 'said' => 'koupelna']))]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection(['who', 'time'])], new Block([], [], 'appointment'));

    expect(array_map(fn (SlotChange $change) => $change->slot, $held->changes))->toBe(['about'])
        ->and($correction->options)->toEqual([['slot' => 'who', 'value' => $who->data, 'cleared' => false], ['slot' => 'time', 'value' => null, 'cleared' => false]]);
});

it('klíče new_rows přeloží na row_id, hodnoty zadrží a řádky nechá vzniknout', function () {
    $delta = new Delta('invoice', [], [], [], [new NewRow('t1', ['quantity' => heldNumber(2), 'unit' => new SlotValue(['kind' => 'unit', 'value' => 'metre'])]), new NewRow('t2', ['quantity' => heldNumber(3)])]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection([RowSlot::newRowKey('t1', 'quantity'), RowSlot::newRowKey('t2', 'quantity')])]);

    expect($correction->slots)->toBe([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')])
        ->and($correction->options)->toEqual([
            ['slot' => RowSlot::key('r1', 'quantity'), 'value' => heldNumber(2)->data, 'cleared' => false],
            ['slot' => RowSlot::key('r2', 'quantity'), 'value' => heldNumber(3)->data, 'cleared' => false],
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

    expect(correctionHeld($delta, [namedCorrection([RowSlot::key('r9', 'quantity')])]))->toBe([$delta, [], []]);
});

it('hodnota druhu, který slot nebere, návrhem není', function () {
    $delta = new Delta('appointment', [SlotChange::set('about', heldNumber(3))]);

    [, [$correction], $discarded] = correctionHeld($delta, [namedCorrection(['about', 'who'])], new Block([], [], 'appointment'));

    expect($correction->options[0])->toBe(['slot' => 'about', 'value' => null, 'cleared' => false])
        ->and($discarded)->toEqual([new DiscardedEntry('about', DiscardReason::WrongValueKind)]);
});

it('cizí druh hodnoty u slotu, který oprava nejmenuje, nechá na stabilizátoru', function () {
    $delta = new Delta('appointment', [SlotChange::set('time', heldNumber(3))]);

    [$held, , $discarded] = correctionHeld($delta, [namedCorrection(['about', 'who'])], new Block([], [], 'appointment'));

    expect($held->changes)->toHaveCount(1)->and($discarded)->toBe([]);
});

it('slot se dvěma změnami nenavrhne a zapíše rozpor', function () {
    $delta = new Delta('appointment', [
        SlotChange::set('about', new SlotValue(['kind' => 'text', 'said' => 'koupelna'])),
        SlotChange::set('about', new SlotValue(['kind' => 'text', 'said' => 'kuchyň'])),
        SlotChange::set('who', new SlotValue(['kind' => 'new_person', 'said' => 'Novák'])),
    ]);

    [$held, [$correction], $discarded] = correctionHeld($delta, [namedCorrection(['about', 'who'])], new Block([], [], 'appointment'));

    expect($held->changes)->toBe([])
        ->and(array_column($correction->options, 'value', 'slot'))->toBe(['about' => null, 'who' => ['kind' => 'new_person', 'said' => 'Novák']])
        ->and($discarded)->toEqual([new DiscardedEntry('about', DiscardReason::ConflictingEntries)]);
});

it('rozpor slotu s vlastní opravou nechá zapsat stabilizátor', function () {
    $delta = new Delta('appointment', [
        SlotChange::set('about', new SlotValue(['kind' => 'text', 'said' => 'koupelna'])),
        SlotChange::set('about', new SlotValue(['kind' => 'text', 'said' => 'kuchyň'])),
    ], [new SlotCorrection('about', 's1', 4, 7)]);

    [$held, [$correction], $discarded] = correctionHeld($delta, [namedCorrection(['about', 'who'])], new Block([], [], 'appointment'));

    expect($held->changes)->toHaveCount(2)
        ->and($correction->options[0]['value'])->toBeNull()
        ->and($discarded)->toBe([]);
});

it('návrh smazat slot rozliší od žádného návrhu', function () {
    $delta = new Delta('appointment', [SlotChange::clear('about')]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection(['about', 'who'])], new Block([], [], 'appointment'));

    expect($held->changes)->toBe([])
        ->and($correction->options)->toBe([['slot' => 'about', 'value' => null, 'cleared' => true], ['slot' => 'who', 'value' => null, 'cleared' => false]]);
});

it('změnu slotu s vlastní opravou v témže průchodu nezadrží, ostatní ano', function () {
    $who = SlotChange::set('who', new SlotValue(['kind' => 'new_person', 'said' => 'Dvořák']));
    $about = SlotChange::set('about', new SlotValue(['kind' => 'text', 'said' => 'koupelna']));
    $delta = new Delta('appointment', [$who, $about], [new SlotCorrection('who', 's1', 4, 7)]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection(['who', 'about'])], new Block([], [], 'appointment'));

    expect($held->changes)->toBe([$who])
        ->and($held->corrections)->toEqual($delta->corrections)
        ->and(array_column($correction->options, 'value', 'slot'))->toBe(['who' => $who->value?->data, 'about' => $about->value?->data]);
});

it('vlastní oprava slotu nového řádku se pozná i s klíčem new_rows', function () {
    $key = RowSlot::newRowKey('t1', 'quantity');
    $delta = new Delta('invoice', [], [new SlotCorrection($key, 's1', 4, 7)], [], [new NewRow('t1', ['quantity' => heldNumber(2)])]);

    [$held] = correctionHeld($delta, [namedCorrection([$key, 'who'])]);

    expect($held->newRows[0]->values)->toEqual(['quantity' => heldNumber(2)]);
});

it('klíč new_rows ve změnách přeloží na row_id a změnu zadrží', function () {
    $key = RowSlot::newRowKey('t1', 'quantity');
    $delta = new Delta('invoice', [SlotChange::set($key, heldNumber(4))], [], [], [new NewRow('t1', [])]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection([$key, 'who'])]);

    expect($held->changes)->toBe([])
        ->and($correction->options[0])->toBe(['slot' => RowSlot::key('r1', 'quantity'), 'value' => heldNumber(4)->data, 'cleared' => false]);
});

it('nový řádek u druhu věty bez řádků oprava nejmenuje', function () {
    $key = RowSlot::newRowKey('t1', 'quantity');
    $delta = new Delta('appointment', [], [], [], [new NewRow('t1', ['quantity' => heldNumber(2)])]);

    [$held, [$correction]] = correctionHeld($delta, [namedCorrection(['who', $key])], new Block([], [], 'invoice'));

    expect($correction->slots)->toBe(['who'])
        ->and($held->newRows[0]->values)->toEqual(['quantity' => heldNumber(2)]);
});
