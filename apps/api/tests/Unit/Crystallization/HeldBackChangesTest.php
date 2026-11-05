<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\DictationWindow;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Stabilizer;
use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Crystallization\WindowResult;
use Tests\Support\Crystallization\DictationRun;
use Tests\TestCase;

/*
 * Změny slotů jmenovaných v nejasné opravě do bloku nejdou (#268, rozhodnutí manažera k PR #466):
 * stabilizátor je vrátí jako návrh, klíče řádků patří bloku a co nesedí, zahodí stejně jako jindy.
 */

uses(TestCase::class);

/**
 * @param  list<AmbiguousCorrection>  $ambiguous
 * @param  list<string>  $unfrozen
 */
function heldBack(Delta $delta, array $ambiguous, ?Block $block = null, array $unfrozen = []): WindowResult
{
    $transcript = new Transcript([new TranscriptSegment('s1', 'ne, tři metry')]);

    return app(Stabilizer::class)->apply($block ?? new Block([], [], $delta->sentenceKind), new DictationWindow($transcript, $delta, DictationRun::context(), $unfrozen, $ambiguous));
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

function heldText(string $said): SlotValue
{
    return new SlotValue(['kind' => 'text', 'said' => $said]);
}

function heldPerson(string $said): SlotValue
{
    return new SlotValue(['kind' => 'new_person', 'said' => $said]);
}

it('bez nejasné opravy nic nenavrhne a změnu pustí', function () {
    $result = heldBack(new Delta('appointment', [SlotChange::set('who', heldPerson('Novák'))]), []);

    expect($result->proposed)->toBe([])
        ->and($result->ambiguous)->toBe([])
        ->and($result->block->slot('who')->value?->data)->toBe(heldPerson('Novák')->data);
});

it('změnu jmenovaného slotu vrátí jako návrh a ostatní změny pustí', function () {
    $who = SlotChange::set('who', heldPerson('Novák'));
    $result = heldBack(new Delta('appointment', [$who, SlotChange::set('about', heldText('koupelna'))]), [namedCorrection(['who', 'time'])]);

    expect($result->proposed)->toEqual([$who])
        ->and($result->block->slot('who')->value)->toBeNull()
        ->and($result->block->slot('about')->value?->data)->toBe(heldText('koupelna')->data)
        ->and($result->discarded)->toBe([]);
});

it('klíče new_rows přeloží na row_id, hodnoty zadrží a řádky nechá vzniknout', function () {
    $delta = new Delta('invoice', [], [], [], [
        new NewRow('t1', ['quantity' => heldNumber(2), 'unit' => new SlotValue(['kind' => 'unit', 'value' => 'metre'])]),
        new NewRow('t2', ['quantity' => heldNumber(3)]),
    ]);

    $result = heldBack($delta, [namedCorrection([RowSlot::newRowKey('t1', 'quantity'), RowSlot::newRowKey('t2', 'quantity')])]);

    expect($result->ambiguous[0]->slots)->toBe([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')])
        ->and(array_map(fn (SlotChange $change) => [$change->slot, $change->value?->data], $result->proposed))->toBe([
            [RowSlot::key('r1', 'quantity'), heldNumber(2)->data],
            [RowSlot::key('r2', 'quantity'), heldNumber(3)->data],
        ])
        ->and($result->block->rows())->toBe(['r1', 'r2'])
        ->and($result->block->slot(RowSlot::key('r1', 'quantity'))->value)->toBeNull()
        ->and($result->block->slot(RowSlot::key('r1', 'unit'))->value?->data)->toBe(['kind' => 'unit', 'value' => 'metre']);
});

it('klíč new_rows ve změnách přeloží na row_id a změnu zadrží', function () {
    $key = RowSlot::newRowKey('t1', 'quantity');

    $result = heldBack(new Delta('invoice', [SlotChange::set($key, heldNumber(4))], [], [], [new NewRow('t1', [])]), [namedCorrection([$key, 'who'])]);

    expect($result->block->slot(RowSlot::key('r1', 'quantity'))->value)->toBeNull()
        ->and($result->proposed[0]->slot)->toBe(RowSlot::key('r1', 'quantity'))
        ->and($result->proposed[0]->value?->data)->toBe(heldNumber(4)->data);
});

it('slot, který do bloku nepatří, oprava nejmenuje', function () {
    $result = heldBack(new Delta('invoice'), [namedCorrection([RowSlot::key('r9', 'quantity'), RowSlot::key('r1', 'quantity'), RowSlot::newRowKey('t9', 'quantity')])], new Block([], ['r1'], 'invoice'));

    expect($result->ambiguous[0]->slots)->toBe([RowSlot::key('r1', 'quantity')]);
});

it('oprava jen s řádky mimo blok vypadne a změny nezadrží', function () {
    $result = heldBack(new Delta('invoice', [SlotChange::set('who', heldPerson('Novák'))]), [namedCorrection([RowSlot::key('r9', 'quantity')])]);

    expect($result->ambiguous)->toBe([])
        ->and($result->proposed)->toBe([])
        ->and($result->block->slot('who')->value?->data)->toBe(heldPerson('Novák')->data);
});

it('nový řádek u druhu věty bez řádků oprava nejmenuje, řádek nevznikne a hodnota se zahodí', function () {
    $key = RowSlot::newRowKey('t1', 'quantity');

    $result = heldBack(new Delta('appointment', [], [], [], [new NewRow('t1', ['quantity' => heldNumber(2)])]), [namedCorrection(['who', $key])], new Block([], [], 'invoice'));

    expect($result->ambiguous[0]->slots)->toBe(['who'])
        ->and($result->block->rows())->toBe([])
        ->and($result->discarded)->toEqual([new DiscardedEntry($key, DiscardReason::UnknownSlot)]);
});

it('hodnota druhu, který slot nebere, návrhem není a zahodí se jednou', function () {
    $result = heldBack(new Delta('appointment', [SlotChange::set('about', heldNumber(3))]), [namedCorrection(['about', 'who'])]);

    expect($result->proposed)->toBe([])
        ->and($result->discarded)->toEqual([new DiscardedEntry('about', DiscardReason::WrongValueKind)]);
});

it('slot se dvěma změnami nenavrhne a rozpor zapíše jednou, jiný slot navrhne', function () {
    $who = SlotChange::set('who', heldPerson('Novák'));
    $delta = new Delta('appointment', [SlotChange::set('about', heldText('koupelna')), SlotChange::set('about', heldText('kuchyň')), $who]);

    $result = heldBack($delta, [namedCorrection(['about', 'who'])]);

    expect($result->proposed)->toEqual([$who])
        ->and($result->block->slot('about')->value)->toBeNull()
        ->and($result->discarded)->toEqual([new DiscardedEntry('about', DiscardReason::ConflictingEntries)]);
});

it('slot, který druh věty nemá, návrhem není a zahodí se', function () {
    $result = heldBack(new Delta('invoice', [SlotChange::set('about', heldText('koupelna'))]), [namedCorrection(['about', 'who'])]);

    expect($result->proposed)->toBe([])
        ->and($result->discarded)->toEqual([new DiscardedEntry('about', DiscardReason::UnknownSlot)]);
});

it('zamčený slot nenavrhne, zapíše zámek', function () {
    $block = (new Block([Slot::empty('who')->changed(heldPerson('Novák'))], [], 'appointment'))->lock('who');

    $result = heldBack(new Delta('appointment', [SlotChange::set('who', heldPerson('Dvořák'))]), [namedCorrection(['who', 'about'])], $block);

    expect($result->proposed)->toBe([])
        ->and($result->discarded)->toEqual([new DiscardedEntry('who', DiscardReason::Locked)]);
});

it('návrh smazat vrátí jako změnu bez hodnoty a blok nezmění', function () {
    $block = new Block([Slot::empty('about')->changed(heldText('lišty'))], [], 'appointment');

    $result = heldBack(new Delta('appointment', [SlotChange::clear('about')]), [namedCorrection(['about', 'who'])], $block);

    expect($result->proposed)->toEqual([SlotChange::clear('about')])
        ->and($result->block->slot('about')->value?->data)->toBe(heldText('lišty')->data);
});

it('změnu slotu s vlastní opravou nezadrží, ostatní ano', function () {
    $who = SlotChange::set('who', heldPerson('Dvořák'));
    $about = SlotChange::set('about', heldText('koupelna'));

    $result = heldBack(new Delta('appointment', [$who, $about], [new SlotCorrection('who', 's1', 4, 7)]), [namedCorrection(['who', 'about'])]);

    expect($result->proposed)->toEqual([$about])
        ->and($result->block->slot('who')->value?->data)->toBe(heldPerson('Dvořák')->data);
});

it('vlastní oprava slotu nového řádku se pozná i s klíčem new_rows', function () {
    $key = RowSlot::newRowKey('t1', 'quantity');

    $result = heldBack(new Delta('invoice', [], [new SlotCorrection($key, 's1', 4, 7)], [], [new NewRow('t1', ['quantity' => heldNumber(2)])]), [namedCorrection([$key, 'who'])]);

    expect($result->proposed)->toBe([])
        ->and($result->block->slot(RowSlot::key('r1', 'quantity'))->value?->data)->toBe(heldNumber(2)->data);
});

it('rozpor slotu s vlastní opravou zapíše a nenavrhne', function () {
    $delta = new Delta('appointment', [SlotChange::set('about', heldText('koupelna')), SlotChange::set('about', heldText('kuchyň'))], [new SlotCorrection('about', 's1', 4, 7)]);

    $result = heldBack($delta, [namedCorrection(['about', 'who'])]);

    expect($result->proposed)->toBe([])
        ->and($result->discarded)->toEqual([new DiscardedEntry('about', DiscardReason::ConflictingEntries)]);
});

it('odmítnutou vlastní opravu jmenovaného slotu vrátí jako návrh', function () {
    $who = SlotChange::set('who', heldPerson('Dvořák'));
    $block = new Block([Slot::empty('who')->changed(heldPerson('Novák'))->frozen('s1')], [], 'appointment');

    $result = heldBack(new Delta('appointment', [$who], [new SlotCorrection('who', 's1', 0, 99)]), [namedCorrection(['who', 'about'])], $block);

    expect($result->proposed)->toEqual([$who])
        ->and($result->block->slot('who')->value?->data)->toBe(heldPerson('Novák')->data)
        ->and($result->discarded)->toHaveCount(1);
});

it('odmítnutá oprava slotu, který oprava nejmenuje, návrhem není', function () {
    $block = new Block([Slot::empty('who')->changed(heldPerson('Novák'))->frozen('s1')], [], 'appointment');

    $result = heldBack(new Delta('appointment', [SlotChange::set('who', heldPerson('Dvořák'))], [new SlotCorrection('who', 's1', 0, 99)]), [namedCorrection(['about', 'time'])], $block);

    expect($result->proposed)->toBe([]);
});

it('zadržený prázdný slot je v bloku prázdný a nový řádek zůstane', function () {
    $key = RowSlot::newRowKey('t1', 'quantity');

    $result = heldBack(new Delta('invoice', [], [], [], [new NewRow('t1', ['quantity' => heldNumber(2)])]), [namedCorrection([$key, 'who'])]);
    $block = $result->block->toArray();
    $slot = collect($block['slots'])->firstWhere('slot', RowSlot::key('r1', 'quantity'));

    expect($block['rows'])->toBe(['r1'])
        ->and($slot['state'])->toBe('empty')
        ->and($slot['value'])->toBeNull();
});

it('otázku k zadrženému slotu nezahodí', function () {
    $question = new SlotQuestion('about', 'K čemu?', []);

    $result = heldBack(new Delta('appointment', [SlotChange::set('about', heldText('koupelna'))], [], [$question]), [namedCorrection(['about', 'who'])]);

    expect($result->proposed)->toHaveCount(1)
        ->and($result->block->slot('about')->state)->toBe(SlotState::Unclear);
});

it('kandidát jmenovaný v opravě okna ani slot držený oknem neztuhne, jiný kandidát ano', function () {
    $block = new Block([
        Slot::empty('who')->changed(heldPerson('Novák')),
        Slot::empty('about')->changed(heldText('lišty')),
        Slot::empty('end')->changed(new SlotValue(['kind' => 'day', 'day' => '2027-03-10'])),
    ], [], 'appointment');

    $result = heldBack(new Delta('appointment'), [namedCorrection(['who', 'time'])], $block, ['about']);

    expect($result->block->slot('who')->state)->toBe(SlotState::Candidate)
        ->and($result->block->slot('about')->state)->toBe(SlotState::Candidate)
        ->and($result->block->slot('end')->state)->toBe(SlotState::Frozen);
});
