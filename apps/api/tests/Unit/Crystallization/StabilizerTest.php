<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;

/*
 * Šev 4 (ADR 0042): stabilizátor nad posloupností změn. Vstup jsou delty se segmenty, ne
 * přepisy. Každé okno přidá jeden finální segment (s1, s2…) s textem
 * „a pak ještě dvě hodiny práce“, pokud případ neříká jinak; slot `who`.
 */

/**
 * Dvě okna, po kterých je `who` ztuhlý Novák za segmentem s2.
 *
 * @return list<array<string, mixed>>
 */
function frozenNovak(): array
{
    return [['changes' => ['who' => 'Novák']], []];
}

test('stabilizátor nad posloupností změn', function (array $windows, SlotState $state, ?string $value, ?string $previous, array $discarded) {
    $run = new DictationRun;
    $reasons = [];

    foreach ($windows as $window) {
        if (isset($window['lock'])) {
            $run->lock($window['lock']);

            continue;
        }

        $reasons = [...$reasons, ...DictationRun::reasons($run->window(...$window)->discarded)];
    }

    $slot = $run->block()->slot('who');

    expect($slot->state)->toBe($state)
        ->and($slot->value)->toEqual($value === null ? null : DictationRun::value($value))
        ->and($slot->previousValue)->toEqual($previous === null ? null : DictationRun::value($previous))
        ->and($reasons)->toBe($discarded);
})->with([
    'kandidát, kterého další okno neuvede, ztuhne' => [
        frozenNovak(), SlotState::Frozen, 'Novák', null, [],
    ],
    'kandidát, kterého další okno mění, zůstane kandidátem' => [
        [['changes' => ['who' => 'Novák']], ['changes' => ['who' => 'Dvořák']]], SlotState::Candidate, 'Dvořák', null, [],
    ],
    'prázdný slot neztuhne nikdy' => [
        [['changes' => ['who' => null]], [], [], []], SlotState::Empty, null, null, [],
    ],
    'smazaný kandidát je prázdný a neztuhne' => [
        [['changes' => ['who' => 'Novák']], ['changes' => ['who' => null]], [], []], SlotState::Empty, null, null, [],
    ],
    'nejasnost z modelu udělá nejasný slot, který neztuhne' => [
        [['changes' => ['who' => 'Novák']], ['questions' => ['who' => 'Který Novák?']], [], []], SlotState::Unclear, 'Novák', null, [],
    ],
    'nejasnost bez hodnoty je nejasný prázdný slot' => [
        [['questions' => ['who' => 'Komu?']], []], SlotState::Unclear, null, null, [],
    ],
    'nejasný slot se změnou bez nejasnosti je zase kandidát' => [
        [['questions' => ['who' => 'Komu?']], ['changes' => ['who' => 'Novák']]], SlotState::Candidate, 'Novák', null, [],
    ],
    'pravidlo modulu druhu věty udělá z nevěrohodné hodnoty nejasný slot' => [
        [['changes' => ['who' => FakeSentenceKind::IMPLAUSIBLE]], []], SlotState::Unclear, FakeSentenceKind::IMPLAUSIBLE, null, [],
    ],
    'ztuhlý slot bez opravy kód nezmění' => [
        [...frozenNovak(), ['changes' => ['who' => 'Dvořák']]], SlotState::Frozen, 'Novák', null, ['who:frozen_without_correction'],
    ],
    'ztuhlý slot bez opravy kód nevyprázdní' => [
        [...frozenNovak(), ['changes' => ['who' => null]]], SlotState::Frozen, 'Novák', null, ['who:frozen_without_correction'],
    ],
    'nejasnost u ztuhlého slotu bez opravy se zahodí' => [
        [...frozenNovak(), ['questions' => ['who' => 'Který?']]], SlotState::Frozen, 'Novák', null, ['who:frozen_without_correction'],
    ],
    'oprava se segmentem po ztuhnutí změní ztuhlý slot a nese předchozí hodnotu' => [
        [...frozenNovak(), ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's3', 0, 5]]]], SlotState::Candidate, 'Dvořák', 'Novák', [],
    ],
    'opravený slot po dalším okně znovu ztuhne a předchozí hodnotu drží' => [
        [...frozenNovak(), ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's3', 0, 5]]], []], SlotState::Frozen, 'Dvořák', 'Novák', [],
    ],
    'oprava může slot vyprázdnit' => [
        [...frozenNovak(), ['changes' => ['who' => null], 'corrections' => [['who', 's3', 0, 5]]]], SlotState::Empty, null, 'Novák', [],
    ],
    'oprava se segmentem, který model viděl při ztuhnutí, se zahodí' => [
        [...frozenNovak(), ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's2', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['who:segment_before_freeze'],
    ],
    'oprava se segmentem před ztuhnutím se zahodí' => [
        [...frozenNovak(), ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's1', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['who:segment_before_freeze'],
    ],
    'oprava s neexistujícím segmentem se zahodí' => [
        [...frozenNovak(), ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's9', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['who:unknown_segment'],
    ],
    'oprava s rozsahem mimo segment se zahodí' => [
        [...frozenNovak(), ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's3', 20, 40]]]], SlotState::Frozen, 'Novák', null, ['who:range_outside_segment'],
    ],
    'oprava bez nové hodnoty ve zmeny se zahodí' => [
        [...frozenNovak(), ['corrections' => [['who', 's3', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['who:correction_without_change'],
    ],
    'segment z pozdějšího okna doloží opravu i později' => [
        [...frozenNovak(), [], ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's3', 0, 5]]]], SlotState::Candidate, 'Dvořák', 'Novák', [],
    ],
    'zamčený slot kód nezmění ani opravou' => [
        [['changes' => ['who' => 'Novák']], ['lock' => 'who'], ['changes' => ['who' => 'Dvořák'], 'corrections' => [['who', 's2', 0, 5]]]], SlotState::Locked, 'Novák', null, ['who:locked'],
    ],
    'zamčený slot nezmění ani nejasnost a neztuhne' => [
        [['changes' => ['who' => 'Novák']], ['lock' => 'who'], ['questions' => ['who' => 'Který?']], []], SlotState::Locked, 'Novák', null, ['who:locked'],
    ],
]);

test('ztuhnutí si pamatuje poslední segment, který model v okně viděl', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák']);
    $run->window(segments: ['Novákovi', 'dvě hodiny']);

    expect($run->block()->slot('who')->frozenAfter)->toBe('s3');
});

test('sloty ztuhnou nezávisle na sobě', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák']);
    $run->window(['quantity' => '2']);
    $run->window();

    expect($run->block()->slot('who')->frozenAfter)->toBe('s2')
        ->and($run->block()->slot('quantity')->frozenAfter)->toBe('s3');
});

test('nejasný slot vytvoří otázku, jednu na slot', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák', 'quantity' => FakeSentenceKind::IMPLAUSIBLE], questions: ['who' => 'Který Novák?']);

    expect($run->block()->questions($run->kind->slots()))->toEqual([
        new SlotQuestion('who', 'Který Novák?'),
        new SlotQuestion('quantity', 'Pravidlo: hodnota není věrohodná.'),
    ]);
});

test('pravidlo nad hodnotou má přednost před nejasností z modelu', function () {
    $run = new DictationRun;
    $run->window(['who' => FakeSentenceKind::IMPLAUSIBLE], questions: ['who' => 'Který?']);

    expect($run->block()->questions($run->kind->slots()))->toEqual([new SlotQuestion('who', 'Pravidlo: hodnota není věrohodná.')]);
});

test('pravidla nad hodnotou volá jen pro novou hodnotu', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák', 'quantity' => null], questions: ['price' => 'Kolik?']);
    $run->window();

    expect($run->kind->checked)->toBe(['who']);
});

test('slot uvedený v okně víckrát kód nezmění a v okně neztuhne', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák']);
    $result = $run->apply(new Delta(FakeSentenceKind::NAME, [
        SlotChange::set('who', DictationRun::value('Dvořák')),
        SlotChange::set('who', DictationRun::value('Svoboda')),
    ]));

    expect($run->block()->slot('who')->state)->toBe(SlotState::Candidate)
        ->and($run->block()->slot('who')->value)->toEqual(DictationRun::value('Novák'))
        ->and(DictationRun::reasons($result->discarded))->toBe(['who:conflicting_entries']);
});

test('neregistrovaný druh věty je chyba nasazení', function () {
    $run = new DictationRun;
    $run->segment('dvě hodiny');

    $run->apply(new Delta('invoice', [SlotChange::set('who', new SlotValue([]))]));
})->throws(LogicException::class, 'Druh věty invoice není registrovaný.');

test('zamčený slot s rozpornými položkami zahodí jako zamčený, ne jako rozpor', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák']);
    $run->lock('who');
    $result = $run->apply(new Delta(FakeSentenceKind::NAME, [
        SlotChange::set('who', DictationRun::value('Dvořák')),
        SlotChange::set('who', DictationRun::value('Svoboda')),
    ]));

    expect(DictationRun::reasons($result->discarded))->toBe(['who:locked']);
});

test('pravidla nad hodnotou dostanou čas okna a pásmo firmy', function () {
    $run = new DictationRun;
    $run->window(['who' => 'Novák']);

    expect($run->kind->contexts)->toEqual([DictationRun::context()]);
});
