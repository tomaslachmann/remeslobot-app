<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Slots\SlotState;
use Tests\Support\Crystallization\DictationRun;
use Tests\TestCase;

/*
 * Blok mezi okny diktátu leží v databázi jako JSON (#268): po načtení je stejný jako před uložením,
 * včetně řádků, ztuhnutí, otázek a předchozí hodnoty opravy.
 */

uses(TestCase::class);

it('blok uložený jako data se načte beze změny', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák'], rows: ['t1' => ['quantity' => '2', 'item' => 'vinyl']]);
    $run->window(questions: [RowSlot::key('r1', 'quantity') => 'Dvě, nebo tři?'], segments: ['dvě nebo tři']);
    $run->window(['who' => 'Dvořák'], corrections: [['who', 's3', 0, 3]], segments: ['ne, Dvořák']);
    $block = $run->block();

    $loaded = Block::fromArray(json_decode(json_encode($block->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));

    expect($loaded)->toEqual($block)
        ->and($loaded->slot('who')->previousValue?->data)->toBe(DictationRun::value('Novák')->data)
        ->and($loaded->slot(RowSlot::key('r1', 'quantity'))->state)->toBe(SlotState::Unclear)
        ->and($loaded->slot(RowSlot::key('r1', 'item'))->frozenAfter)->toBe('s2');
});

it('prázdný blok bez druhu věty se načte jako prázdný', function () {
    expect(Block::fromArray((new Block)->toArray()))->toEqual(new Block);
});
