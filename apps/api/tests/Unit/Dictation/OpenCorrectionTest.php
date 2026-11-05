<?php

use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Corrections\OpenCorrections;

/*
 * Kdy platná oprava jednoho slotu vyřeší otevřenou opravu se dvěma sloty (#268, review 2 PR #466):
 * jen oprava jednoho ze jmenovaných slotů nad týmž úsekem téhož segmentu.
 */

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

/** @param  non-empty-list<string>  $slots */
function correctionIn(string $segment, ?string $quote, array $slots = ['who', 'about']): OpenCorrection
{
    return new OpenCorrection($slots, $segment, 4, 13, $quote, array_map(fn (string $slot) => ['slot' => $slot, 'value' => null, 'cleared' => false], $slots));
}

it('platná oprava nahradí opravu bez citace se stejnými sloty, v jakémkoli pořadí slotů', function () {
    $after = OpenCorrections::after([correctionIn('s9', null)], [correctionIn('s1', 'u Dvořáka', ['about', 'who'])], []);

    expect($after)->toHaveCount(1)
        ->and($after[0]->segmentId)->toBe('s1');
});

it('oprava bez citace platnou se stejnými sloty nepřepíše', function () {
    $after = OpenCorrections::after([correctionIn('s1', 'u Dvořáka')], [correctionIn('s9', null)], []);

    expect($after)->toHaveCount(1)
        ->and($after[0]->quote)->toBe('u Dvořáka');
});

it('oprava bez citace nad týmž úsekem platnou taky nepřepíše', function () {
    expect(OpenCorrections::after([correctionIn('s1', 'u Dvořáka')], [correctionIn('s1', null)], [])[0]->quote)->toBe('u Dvořáka');
});

it('opravy bez citace se stejnými sloty jsou jedna oprava', function () {
    expect(OpenCorrections::after([correctionIn('s8', null)], [correctionIn('s9', null)], []))->toHaveCount(1);
});

it('oprava s jinými sloty zůstane vedle opravy bez citace', function () {
    expect(OpenCorrections::after([correctionIn('s9', null)], [correctionIn('s1', 'u Dvořáka', ['who', 'time'])], []))->toHaveCount(2)
        ->and(OpenCorrections::after([correctionIn('s9', null)], [correctionIn('s1', 'u Dvořáka', ['who', 'about', 'time'])], []))->toHaveCount(2);
});

it('dvě platné opravy se stejnými sloty v různých úsecích jsou dvě opravy', function () {
    expect(OpenCorrections::after([correctionIn('s1', 'u Nováka')], [correctionIn('s2', 'u Dvořáka')], []))->toHaveCount(2);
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

    $kept = OpenCorrections::after([$earlier], [correctionProposing([['slot' => 'who', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]])], []);
    $changed = OpenCorrections::after([$earlier], [correctionProposing([['slot' => 'who', 'value' => $dvorak, 'cleared' => false], ['slot' => 'about', 'value' => ['kind' => 'text', 'said' => 'koupelna'], 'cleared' => false]])], []);
    $cleared = OpenCorrections::after([$earlier], [correctionProposing([['slot' => 'who', 'value' => null, 'cleared' => true], ['slot' => 'about', 'value' => null, 'cleared' => false]])], []);

    expect($kept)->toHaveCount(1)->and($kept[0]->options)->toBe($earlier->options)
        ->and(array_column($changed[0]->options, 'value', 'slot'))->toBe(['who' => $dvorak, 'about' => ['kind' => 'text', 'said' => 'koupelna']])
        ->and($cleared[0]->options[0])->toBe(['slot' => 'who', 'value' => null, 'cleared' => true]);
});

it('slot, který dřívější oprava nejmenovala, návrh nezdědí', function () {
    $earlier = new OpenCorrection(['time', 'about'], 's1', 4, 13, 'u Dvořáka', [['slot' => 'time', 'value' => ['kind' => 'day'], 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]]);
    $later = correctionProposing([['slot' => 'who', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]]);

    expect(OpenCorrections::after([$earlier], [$later], [])[0]->options)->toBe($later->options);
});

it('dvě opravy se stejným segmentem a rozsahem jsou jedna, i s prázdným rozsahem', function (int $from, int $to) {
    $first = new OpenCorrection(['who', 'about'], 's1', $from, $to, null, [['slot' => 'who', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]]);
    $second = new OpenCorrection(['time', 'about'], 's1', $from, $to, null, [['slot' => 'time', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]]);

    expect(OpenCorrections::after([], [$first, $second], []))->toHaveCount(1)
        ->and(OpenCorrections::after([], [$first, new OpenCorrection(['time', 'about'], 's1', $from + 1, $to + 1, null, $second->options)], []))->toHaveCount(2);
})->with([
    'prázdný rozsah' => [5, 5],
    'obrácený rozsah' => [7, 3],
]);

it('sloty k držení jsou jmenované sloty všech otevřených oprav, každý jednou', function () {
    expect(OpenCorrections::namedSlots([correctionIn('s1', 'a'), correctionIn('s2', 'b', ['who', 'time'])]))->toBe(['who', 'about', 'time'])
        ->and(OpenCorrections::namedSlots([]))->toBe([]);
});
