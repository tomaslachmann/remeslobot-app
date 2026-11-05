<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\NamedSlots;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Corrections\OpenCorrections;

/*
 * Kdy platná oprava jednoho slotu vyřeší otevřenou opravu se dvěma sloty (#268, review 2 PR #466):
 * jen oprava jednoho ze jmenovaných slotů nad týmž úsekem téhož segmentu.
 */

/**
 * Otevřené opravy po průchodu; bez bloků průchod žádný slot nezměnil.
 *
 * @param  list<OpenCorrection>  $open
 * @param  list<OpenCorrection>  $raised
 * @param  list<SlotCorrection>  $resolved
 * @return list<OpenCorrection>
 */
function correctionsAfter(array $open, array $raised, array $resolved, ?Block $before = null, ?Block $after = null): array
{
    return OpenCorrections::after($open, $raised, $resolved, $before ?? new Block, $after ?? new Block);
}

function openWhoAbout(): OpenCorrection
{
    return new OpenCorrection(['who', 'about'], 's3', 4, 13, 'u Dvořáka', [['slot' => 'who', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]]);
}

it('oprava jmenovaného slotu nad týmž úsekem otevřenou opravu vyřeší', function () {
    expect(openWhoAbout()->resolvedBy(new SlotCorrection('who', 's3', 6, 13)))->toBeTrue();
});

it('platná oprava jiného slotu ani jiného úseku otevřenou opravu nevyřeší', function (SlotCorrection $correction) {
    expect(openWhoAbout()->resolvedBy($correction))->toBeFalse();
})->with([
    'jiný slot nad týmž úsekem' => [new SlotCorrection('time', 's3', 4, 13)],
    'týž slot v jiném segmentu' => [new SlotCorrection('who', 's2', 4, 13)],
    'týž slot před úsekem' => [new SlotCorrection('who', 's3', 0, 4)],
    'týž slot za úsekem' => [new SlotCorrection('who', 's3', 13, 20)],
]);

/**
 * @param  non-empty-list<string>  $slots
 * @return list<array{slot: string, value: null, cleared: false}>
 */
function correctionOptions(array $slots): array
{
    return array_map(fn (string $slot) => ['slot' => $slot, 'value' => null, 'cleared' => false], $slots);
}

/** @param  non-empty-list<string>  $slots */
function correctionIn(string $segment, ?string $quote, array $slots = ['who', 'about']): OpenCorrection
{
    return new OpenCorrection($slots, $segment, 4, 13, $quote, array_map(fn (string $slot) => ['slot' => $slot, 'value' => null, 'cleared' => false], $slots));
}

it('platná oprava nahradí opravu bez citace se stejnými sloty, v jakémkoli pořadí slotů', function () {
    $after = correctionsAfter([correctionIn('s9', null)], [correctionIn('s1', 'u Dvořáka', ['about', 'who'])], []);

    expect($after)->toHaveCount(1)
        ->and($after[0]->segmentId)->toBe('s1');
});

it('oprava bez citace platnou se stejnými sloty nepřepíše', function () {
    $after = correctionsAfter([correctionIn('s1', 'u Dvořáka')], [correctionIn('s9', null)], []);

    expect($after)->toHaveCount(1)
        ->and($after[0]->quote)->toBe('u Dvořáka');
});

it('oprava bez citace nad týmž úsekem platnou taky nepřepíše', function () {
    expect(correctionsAfter([correctionIn('s1', 'u Dvořáka')], [correctionIn('s1', null)], [])[0]->quote)->toBe('u Dvořáka');
});

it('opravy bez citace se stejnými sloty jsou jedna oprava', function () {
    expect(correctionsAfter([correctionIn('s8', null)], [correctionIn('s9', null)], []))->toHaveCount(1);
});

it('oprava s jinými sloty zůstane vedle opravy bez citace', function () {
    expect(correctionsAfter([correctionIn('s9', null)], [correctionIn('s1', 'u Dvořáka', ['who', 'time'])], []))->toHaveCount(2)
        ->and(correctionsAfter([correctionIn('s9', null)], [correctionIn('s1', 'u Dvořáka', ['who', 'about', 'time'])], []))->toHaveCount(2);
});

it('dvě platné opravy se stejnými sloty v různých úsecích jsou dvě opravy', function () {
    expect(correctionsAfter([correctionIn('s1', 'u Nováka')], [correctionIn('s2', 'u Dvořáka')], []))->toHaveCount(2);
});

/**
 * Oprava `[who, about]` nad týmž úsekem s návrhy `$options`.
 *
 * @param  list<array{slot: string, value: array<string, mixed>|null, cleared: bool}>  $options
 */
function correctionProposing(array $options): OpenCorrection
{
    return new OpenCorrection(['who', 'about'], 's1', 4, 13, 'u Dvořáka', $options);
}

it('nahrazení zachová dřívější návrh, když nová oprava žádný nemá', function () {
    $novak = ['kind' => 'new_person', 'said' => 'Novák'];
    $dvorak = ['kind' => 'new_person', 'said' => 'Dvořák'];
    $earlier = correctionProposing([['slot' => 'who', 'value' => $novak, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => true]]);

    $block = settledBlock('lišty', 'Černý');
    $kept = correctionsAfter([$earlier], [correctionProposing([['slot' => 'who', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]])], [], $block, $block);
    $changed = correctionsAfter([$earlier], [correctionProposing([['slot' => 'who', 'value' => $dvorak, 'cleared' => false], ['slot' => 'about', 'value' => ['kind' => 'text', 'said' => 'koupelna'], 'cleared' => false]])], [], $block, $block);
    $cleared = correctionsAfter([$earlier], [correctionProposing([['slot' => 'who', 'value' => null, 'cleared' => true], ['slot' => 'about', 'value' => null, 'cleared' => false]])], [], $block, $block);

    expect($kept)->toHaveCount(1)->and($kept[0]->options)->toBe($earlier->options)
        ->and(array_column($changed[0]->options, 'value', 'slot'))->toBe(['who' => $dvorak, 'about' => ['kind' => 'text', 'said' => 'koupelna']])
        ->and($cleared[0]->options[0])->toBe(['slot' => 'who', 'value' => null, 'cleared' => true]);
});

it('slot, který dřívější oprava nejmenovala, návrh nezdědí', function () {
    $earlier = new OpenCorrection(['time', 'about'], 's1', 4, 13, 'u Dvořáka', [['slot' => 'time', 'value' => ['kind' => 'day'], 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]]);
    $later = correctionProposing([['slot' => 'who', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]]);

    expect(correctionsAfter([$earlier], [$later], [])[0]->options)->toBe($later->options);
});

it('opravy s různými sloty jsou různé opravy i nad překrytým nebo prázdným rozsahem', function (int $firstFrom, int $firstTo, int $secondFrom, int $secondTo) {
    $first = new OpenCorrection(['who', 'about'], 's2', $firstFrom, $firstTo, null, correctionOptions(['who', 'about']));
    $second = new OpenCorrection(['time', 'end'], 's2', $secondFrom, $secondTo, null, correctionOptions(['time', 'end']));

    expect(correctionsAfter([], [$first, $second], []))->toEqual([$first, $second]);
})->with([
    'prázdný rozsah' => [5, 5, 5, 5],
    'překryv' => [0, 8, 5, 15],
]);

it('překryv se společným slotem je tatáž oprava, bez překryvu ne', function () {
    $first = new OpenCorrection(['who', 'about'], 's2', 0, 8, 'ne, u Dv', correctionOptions(['who', 'about']));

    expect(correctionsAfter([$first], [new OpenCorrection(['about', 'time'], 's2', 5, 15, 'u Dvořáka', correctionOptions(['about', 'time']))], []))->toHaveCount(1)
        ->and(correctionsAfter([$first], [new OpenCorrection(['about', 'time'], 's2', 8, 15, 'ořáka', correctionOptions(['about', 'time']))], []))->toHaveCount(2);
});

it('oprava bez citace s jinými sloty nad stejným rozsahem zůstane vedle sebe a sloty je rozliší', function () {
    $window = correctionsAfter([], [new OpenCorrection(['who', 'about'], 's9', 0, 2, null, correctionOptions(['who', 'about'])), new OpenCorrection(['time', 'end'], 's2', 0, 2, 'ne', correctionOptions(['time', 'end']))], []);

    $after = correctionsAfter($window, [new OpenCorrection(['who', 'about'], 's2', 0, 2, 'ne', correctionOptions(['who', 'about']))], []);

    expect(array_map(fn (OpenCorrection $correction) => [$correction->segmentId, $correction->from, $correction->to, $correction->slots], $after))->toBe([
        ['s2', 0, 2, ['who', 'about']],
        ['s2', 0, 2, ['time', 'end']],
    ]);
});

it('návrh z průchodu rozliší hodnotu, smazání a žádný návrh', function () {
    $correction = OpenCorrection::of(new AmbiguousCorrection(['who', 'about', 'time'], 's1', 0, 2), new Transcript([new TranscriptSegment('s1', 'ne, u Dvořáka')]), [
        SlotChange::set('who', new SlotValue(['kind' => 'new_person', 'said' => 'Dvořák'])),
        SlotChange::clear('about'),
    ]);

    expect($correction->options)->toBe([
        ['slot' => 'who', 'value' => ['kind' => 'new_person', 'said' => 'Dvořák'], 'cleared' => false],
        ['slot' => 'about', 'value' => null, 'cleared' => true],
        ['slot' => 'time', 'value' => null, 'cleared' => false],
    ]);
});

/** Blok termínu s hodnotami `$about` a `$who` (kandidáti), prázdné se neuvedou. */
function settledBlock(?string $about, ?string $who = null): Block
{
    $slots = [];
    if ($about !== null) {
        $slots[] = Slot::empty('about')->changed(new SlotValue(['kind' => 'text', 'said' => $about]));
    }
    if ($who !== null) {
        $slots[] = Slot::empty('who')->changed(new SlotValue(['kind' => 'new_person', 'said' => $who]));
    }

    return new Block($slots, [], 'appointment');
}

/**
 * Oprava `[about, who]` s návrhy.
 *
 * @param  array<string, mixed>|null  $about
 * @param  array<string, mixed>|null  $who
 */
function settling(?array $about, ?array $who, bool $aboutCleared = false): OpenCorrection
{
    return new OpenCorrection(['about', 'who'], 's1', 0, 7, 'ne', [
        ['slot' => 'about', 'value' => $about, 'cleared' => $aboutCleared],
        ['slot' => 'who', 'value' => $who, 'cleared' => false],
    ]);
}

it('slot, který návrh už drží, vypadne a návrh druhého zůstane', function () {
    $block = settledBlock('lišty');

    $after = settling(['said' => 'lišty', 'kind' => 'text'], ['kind' => 'new_person', 'said' => 'Dvořák'])->after($block, $block);

    expect($after?->slots)->toBe(['who'])
        ->and($after?->options)->toBe([['slot' => 'who', 'value' => ['kind' => 'new_person', 'said' => 'Dvořák'], 'cleared' => false]]);
});

it('návrh smazat prázdný slot vypadne, u slotu s hodnotou zůstane', function () {
    $who = ['kind' => 'new_person', 'said' => 'Dvořák'];

    expect(settling(null, $who, true)->after(settledBlock(null), settledBlock(null))?->slots)->toBe(['who'])
        ->and(settling(null, $who, true)->after(settledBlock('lišty'), settledBlock('lišty'))?->slots)->toBe(['about', 'who']);
});

it('návrh smazat je návrh: po výpadku druhého slotu oprava zůstane', function () {
    $block = settledBlock('lišty', 'Dvořák');

    $after = settling(null, ['kind' => 'new_person', 'said' => 'Dvořák'], true)->after($block, $block);

    expect($after?->options)->toBe([['slot' => 'about', 'value' => null, 'cleared' => true]]);
});

it('slot, který průchod změnil, vypadne i s jiným návrhem', function () {
    $after = settling(['kind' => 'text', 'said' => 'obklady'], ['kind' => 'new_person', 'said' => 'Dvořák'])->after(settledBlock('lišty'), settledBlock('dlažba'));

    expect($after?->slots)->toBe(['who']);
});

it('změna jen v pořadí klíčů změnou není', function () {
    $correction = settling(null, null);
    $reordered = new Block([Slot::empty('about')->changed(new SlotValue(['said' => 'lišty', 'kind' => 'text']))], [], 'appointment');

    expect($correction->after(settledBlock('lišty'), $reordered))->toBe($correction);
});

it('když zbylým slotům nezůstane návrh, oprava zaniká', function (OpenCorrection $correction, Block $before, Block $after) {
    expect($correction->after($before, $after))->toBeNull();
})->with([
    'změněný slot bez návrhu a druhý bez návrhu' => fn () => [settling(null, null), settledBlock('lišty'), settledBlock('dlažba')],
    'změněný slot s návrhem a druhý bez návrhu' => fn () => [settling(['kind' => 'text', 'said' => 'obklady'], null), settledBlock('lišty'), settledBlock('dlažba')],
    'návrh už v bloku a druhý bez návrhu' => fn () => [settling(['kind' => 'text', 'said' => 'lišty'], null), settledBlock('lišty'), settledBlock('lišty')],
    'všechny sloty vypadly' => fn () => [settling(['kind' => 'text', 'said' => 'lišty'], ['kind' => 'new_person', 'said' => 'Dvořák']), settledBlock('lišty', 'Dvořák'), settledBlock('lišty', 'Dvořák')],
]);

it('oprava bez návrhu, ze které nic nevypadlo, zůstane', function () {
    $correction = settling(null, null);

    expect($correction->after(settledBlock('lišty'), settledBlock('lišty')))->toBe($correction);
});

it('návrh, který se od hodnoty liší a slot se nezměnil, zůstane', function () {
    $correction = settling(['kind' => 'text', 'said' => 'obklady'], null);

    expect($correction->after(settledBlock('lišty'), settledBlock('lišty')))->toBe($correction);
});

it('průchod uplatní pravidlo na dřívější i novou opravu', function () {
    $open = new OpenCorrection(['about', 'time'], 's1', 0, 2, 'ne', [['slot' => 'about', 'value' => ['kind' => 'text', 'said' => 'obklady'], 'cleared' => false], ['slot' => 'time', 'value' => null, 'cleared' => false]]);
    $raised = new OpenCorrection(['who', 'end'], 's2', 0, 2, 'ne', [['slot' => 'who', 'value' => ['kind' => 'new_person', 'said' => 'Novák'], 'cleared' => false], ['slot' => 'end', 'value' => null, 'cleared' => false]]);

    expect(correctionsAfter([$open], [$raised], [], settledBlock('lišty', 'Novák'), settledBlock('dlažba', 'Novák')))->toBe([]);
});

it('sloty k držení jsou jmenované sloty všech oprav, každý jednou', function () {
    expect(NamedSlots::of([correctionIn('s1', 'a'), correctionIn('s2', 'b', ['who', 'time'])]))->toBe(['who', 'about', 'time'])
        ->and(NamedSlots::of([]))->toBe([]);
});
