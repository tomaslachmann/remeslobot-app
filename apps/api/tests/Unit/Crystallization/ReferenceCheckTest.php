<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\References\KnownReferences;
use App\Domain\Crystallization\References\ReferenceCheck;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use Tests\TestCase;

/*
 * Hodnota smí odkazovat jen na lidi a položky ceníku z kontextu, který okno modelu poslalo
 * (#268, rozhodnutí manažera k PR #454); jinak ji kontrola zahodí jako `unknown_reference`.
 */

uses(TestCase::class);

/** @param  list<string>  $people
 * @param  list<string>  $items */
function knownReferencesFor(array $people, array $items = []): KnownReferences
{
    return new KnownReferences([PersonValue::NAME => $people, ItemValue::NAME => $items]);
}

it('změna, hodnota nového řádku i možnost otázky s id mimo kontext se zahodí, ostatní zůstane', function () {
    $known = new SlotValue(['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák']);
    $unknown = new SlotValue(['kind' => 'person', 'person_id' => 'p9', 'said' => 'Dvořák']);
    $item = new SlotValue(['kind' => 'item', 'item_id' => 'i9', 'said_name' => 'vinyl']);
    $newPerson = new SlotValue(['kind' => 'new_person', 'said' => 'Dvořák']);
    $quantity = new SlotValue(['kind' => 'number', 'value' => 2]);
    $output = new WindowOutput(new Delta('invoice',
        changes: [SlotChange::set('who', $unknown), SlotChange::clear(RowSlot::key('r1', 'item'))],
        questions: [new SlotQuestion('who', 'Novák, nebo Dvořák?', [$known, $unknown, $newPerson])],
        newRows: [new NewRow('t1', ['item' => $item, 'quantity' => $quantity])],
    ), [new DiscardedEntry('who', DiscardReason::InvalidValue)], 'a zavolej mu');

    $checked = app(ReferenceCheck::class)->filter($output, knownReferencesFor(['p1']));

    expect($checked->delta->changes)->toEqual([SlotChange::clear(RowSlot::key('r1', 'item'))])
        ->and($checked->delta->questions)->toEqual([new SlotQuestion('who', 'Novák, nebo Dvořák?', [$known, $newPerson])])
        ->and($checked->delta->newRows)->toEqual([new NewRow('t1', ['quantity' => $quantity])])
        ->and($checked->remainder)->toBe('a zavolej mu')
        ->and($checked->discarded)->toEqual([
            new DiscardedEntry('who', DiscardReason::InvalidValue),
            new DiscardedEntry('who', DiscardReason::UnknownReference),
            new DiscardedEntry(RowSlot::newRowKey('t1', 'item'), DiscardReason::UnknownReference),
            new DiscardedEntry('who', DiscardReason::UnknownReference),
        ]);
});

it('id se porovnává přesně, jak ho kontext poslal', function () {
    $output = new WindowOutput(new Delta('invoice', changes: [SlotChange::set('who', new SlotValue(['kind' => 'person', 'person_id' => 'P1', 'said' => 'Novák']))]));

    expect(app(ReferenceCheck::class)->filter($output, knownReferencesFor(['p1']))->delta->changes)->toBe([]);
});

it('who s id položky a item s id člověka neprojdou, správné odkazy ano', function () {
    $personAsItem = new SlotValue(['kind' => 'person', 'person_id' => 'i1', 'said' => 'baterie']);
    $itemAsPerson = new SlotValue(['kind' => 'item', 'item_id' => 'p1', 'said_name' => 'Novák']);
    $person = new SlotValue(['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák']);
    $item = new SlotValue(['kind' => 'item', 'item_id' => 'i1', 'said_name' => 'baterie']);
    $output = new WindowOutput(new Delta('invoice', changes: [
        SlotChange::set('who', $personAsItem),
        SlotChange::set('who', $person),
        SlotChange::set(RowSlot::key('r1', 'item'), $itemAsPerson),
        SlotChange::set(RowSlot::key('r1', 'item'), $item),
    ]));

    $checked = app(ReferenceCheck::class)->filter($output, knownReferencesFor(['p1'], ['i1']));

    expect($checked->delta->changes)->toEqual([SlotChange::set('who', $person), SlotChange::set(RowSlot::key('r1', 'item'), $item)])
        ->and($checked->discarded)->toEqual([
            new DiscardedEntry('who', DiscardReason::UnknownReference),
            new DiscardedEntry(RowSlot::key('r1', 'item'), DiscardReason::UnknownReference),
        ]);
});
