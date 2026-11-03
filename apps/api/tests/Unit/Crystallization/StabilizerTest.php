<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;

/*
 * Šev 4 (ADR 0042): stabilizátor nad posloupností změn. Vstup jsou delty se segmenty, ne
 * přepisy. Každé okno přidá jeden finální segment (s1, s2…) s textem
 * „a pak ještě dvě hodiny práce“, pokud případ neříká jinak; slot `kdo`.
 */

/**
 * Dvě okna, po kterých je `kdo` ztuhlý Novák za segmentem s2.
 *
 * @return list<array<string, mixed>>
 */
function frozenNovak(): array
{
    return [['changes' => ['kdo' => 'Novák']], []];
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

    $slot = $run->block()->slot('kdo');

    expect($slot->state)->toBe($state)
        ->and($slot->value)->toEqual($value === null ? null : DictationRun::value($value))
        ->and($slot->previousValue)->toEqual($previous === null ? null : DictationRun::value($previous))
        ->and($reasons)->toBe($discarded);
})->with([
    'kandidát, kterého další okno neuvede, ztuhne' => [
        frozenNovak(), SlotState::Frozen, 'Novák', null, [],
    ],
    'kandidát, kterého další okno mění, zůstane kandidátem' => [
        [['changes' => ['kdo' => 'Novák']], ['changes' => ['kdo' => 'Dvořák']]], SlotState::Candidate, 'Dvořák', null, [],
    ],
    'prázdný slot neztuhne nikdy' => [
        [['changes' => ['kdo' => null]], [], [], []], SlotState::Empty, null, null, [],
    ],
    'smazaný kandidát je prázdný a neztuhne' => [
        [['changes' => ['kdo' => 'Novák']], ['changes' => ['kdo' => null]], [], []], SlotState::Empty, null, null, [],
    ],
    'nejasnost z modelu udělá nejasný slot, který neztuhne' => [
        [['changes' => ['kdo' => 'Novák']], ['questions' => ['kdo' => 'Který Novák?']], [], []], SlotState::Unclear, 'Novák', null, [],
    ],
    'nejasnost bez hodnoty je nejasný prázdný slot' => [
        [['questions' => ['kdo' => 'Komu?']], []], SlotState::Unclear, null, null, [],
    ],
    'nejasný slot se změnou bez nejasnosti je zase kandidát' => [
        [['questions' => ['kdo' => 'Komu?']], ['changes' => ['kdo' => 'Novák']]], SlotState::Candidate, 'Novák', null, [],
    ],
    'pravidlo modulu druhu věty udělá z nevěrohodné hodnoty nejasný slot' => [
        [['changes' => ['kdo' => FakeSentenceKind::IMPLAUSIBLE]], []], SlotState::Unclear, FakeSentenceKind::IMPLAUSIBLE, null, [],
    ],
    'ztuhlý slot bez opravy kód nezmění' => [
        [...frozenNovak(), ['changes' => ['kdo' => 'Dvořák']]], SlotState::Frozen, 'Novák', null, ['kdo:frozen_without_correction'],
    ],
    'ztuhlý slot bez opravy kód nevyprázdní' => [
        [...frozenNovak(), ['changes' => ['kdo' => null]]], SlotState::Frozen, 'Novák', null, ['kdo:frozen_without_correction'],
    ],
    'nejasnost u ztuhlého slotu bez opravy se zahodí' => [
        [...frozenNovak(), ['questions' => ['kdo' => 'Který?']]], SlotState::Frozen, 'Novák', null, ['kdo:frozen_without_correction'],
    ],
    'oprava se segmentem po ztuhnutí změní ztuhlý slot a nese předchozí hodnotu' => [
        [...frozenNovak(), ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's3', 0, 5]]]], SlotState::Candidate, 'Dvořák', 'Novák', [],
    ],
    'opravený slot po dalším okně znovu ztuhne a předchozí hodnotu drží' => [
        [...frozenNovak(), ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's3', 0, 5]]], []], SlotState::Frozen, 'Dvořák', 'Novák', [],
    ],
    'oprava může slot vyprázdnit' => [
        [...frozenNovak(), ['changes' => ['kdo' => null], 'corrections' => [['kdo', 's3', 0, 5]]]], SlotState::Empty, null, 'Novák', [],
    ],
    'oprava se segmentem, který model viděl při ztuhnutí, se zahodí' => [
        [...frozenNovak(), ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's2', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['kdo:segment_before_freeze'],
    ],
    'oprava se segmentem před ztuhnutím se zahodí' => [
        [...frozenNovak(), ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's1', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['kdo:segment_before_freeze'],
    ],
    'oprava s neexistujícím segmentem se zahodí' => [
        [...frozenNovak(), ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's9', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['kdo:unknown_segment'],
    ],
    'oprava s rozsahem mimo segment se zahodí' => [
        [...frozenNovak(), ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's3', 20, 40]]]], SlotState::Frozen, 'Novák', null, ['kdo:range_outside_segment'],
    ],
    'oprava bez nové hodnoty ve zmeny se zahodí' => [
        [...frozenNovak(), ['corrections' => [['kdo', 's3', 0, 5]]]], SlotState::Frozen, 'Novák', null, ['kdo:correction_without_change'],
    ],
    'segment z pozdějšího okna doloží opravu i později' => [
        [...frozenNovak(), [], ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's3', 0, 5]]]], SlotState::Candidate, 'Dvořák', 'Novák', [],
    ],
    'zamčený slot kód nezmění ani opravou' => [
        [['changes' => ['kdo' => 'Novák']], ['lock' => 'kdo'], ['changes' => ['kdo' => 'Dvořák'], 'corrections' => [['kdo', 's2', 0, 5]]]], SlotState::Locked, 'Novák', null, ['kdo:locked'],
    ],
    'zamčený slot nezmění ani nejasnost a neztuhne' => [
        [['changes' => ['kdo' => 'Novák']], ['lock' => 'kdo'], ['questions' => ['kdo' => 'Který?']], []], SlotState::Locked, 'Novák', null, ['kdo:locked'],
    ],
]);

test('ztuhnutí si pamatuje poslední segment, který model v okně viděl', function () {
    $run = new DictationRun;
    $run->window(['kdo' => 'Novák']);
    $run->window(segments: ['Novákovi', 'dvě hodiny']);

    expect($run->block()->slot('kdo')->frozenAfter)->toBe('s3');
});

test('sloty ztuhnou nezávisle na sobě', function () {
    $run = new DictationRun;
    $run->window(['kdo' => 'Novák']);
    $run->window(['mnozstvi' => '2']);
    $run->window();

    expect($run->block()->slot('kdo')->frozenAfter)->toBe('s2')
        ->and($run->block()->slot('mnozstvi')->frozenAfter)->toBe('s3');
});

test('nejasný slot vytvoří otázku, jednu na slot', function () {
    $run = new DictationRun;
    $run->window(['kdo' => 'Novák', 'mnozstvi' => FakeSentenceKind::IMPLAUSIBLE], questions: ['kdo' => 'Který Novák?']);

    expect($run->block()->questions())->toEqual([
        new SlotQuestion('kdo', 'Který Novák?'),
        new SlotQuestion('mnozstvi', 'Pravidlo: hodnota není věrohodná.'),
    ]);
});

test('pravidlo nad hodnotou má přednost před nejasností z modelu', function () {
    $run = new DictationRun;
    $run->window(['kdo' => FakeSentenceKind::IMPLAUSIBLE], questions: ['kdo' => 'Který?']);

    expect($run->block()->questions())->toEqual([new SlotQuestion('kdo', 'Pravidlo: hodnota není věrohodná.')]);
});

test('pravidla nad hodnotou volá jen pro novou hodnotu', function () {
    $run = new DictationRun;
    $run->window(['kdo' => 'Novák', 'mnozstvi' => null], questions: ['cena' => 'Kolik?']);
    $run->window();

    expect($run->kind->checked)->toBe(['kdo']);
});

test('slot uvedený v okně víckrát kód nezmění a v okně neztuhne', function () {
    $run = new DictationRun;
    $run->window(['kdo' => 'Novák']);
    $result = $run->apply(new Delta(FakeSentenceKind::NAME, [
        SlotChange::set('kdo', DictationRun::value('Dvořák')),
        SlotChange::set('kdo', DictationRun::value('Svoboda')),
    ]));

    expect($run->block()->slot('kdo')->state)->toBe(SlotState::Candidate)
        ->and($run->block()->slot('kdo')->value)->toEqual(DictationRun::value('Novák'))
        ->and(DictationRun::reasons($result->discarded))->toBe(['kdo:conflicting_entries']);
});

test('neregistrovaný druh věty je chyba nasazení', function () {
    $run = new DictationRun;
    $run->segment('dvě hodiny');

    $run->apply(new Delta('invoice', [SlotChange::set('kdo', new SlotValue([]))]));
})->throws(LogicException::class, 'Druh věty invoice není registrovaný.');

test('rozsah opravy se počítá nad textem se sloučenými mezerami', function (string $text, int $from, int $to, bool $inside) {
    expect((new TranscriptSegment('s1', $text))->contains($from, $to))->toBe($inside);
})->with([
    'celý text' => ['dvě hodiny', 0, 10, true],
    'za koncem' => ['dvě hodiny', 0, 11, false],
    'záporný začátek' => ['dvě hodiny', -1, 3, false],
    'prázdný rozsah' => ['dvě hodiny', 3, 3, false],
    'obrácený rozsah' => ['dvě hodiny', 5, 3, false],
    'běhy mezer se sloučí' => ["  dvě \t\n  hodiny  ", 4, 10, true],
    'okrajové mezery se nepočítají' => ['  dvě hodiny  ', 0, 11, false],
    'jen mezera' => ['dvě hodiny', 3, 4, false],
    'znaky, ne bajty' => ['žluťoučký', 0, 9, true],
]);
