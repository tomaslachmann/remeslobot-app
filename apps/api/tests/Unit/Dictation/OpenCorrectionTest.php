<?php

use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Dictation\Corrections\OpenCorrection;

/*
 * Kdy platná oprava jednoho slotu vyřeší otevřenou opravu se dvěma sloty (#268, review 2 PR #466):
 * jen oprava jednoho ze jmenovaných slotů nad týmž úsekem téhož segmentu.
 */

function openWhoAbout(): OpenCorrection
{
    return new OpenCorrection(['who', 'about'], 's3', 4, 13, 'u Dvořáka', [['slot' => 'who', 'value' => null], ['slot' => 'about', 'value' => null]]);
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
