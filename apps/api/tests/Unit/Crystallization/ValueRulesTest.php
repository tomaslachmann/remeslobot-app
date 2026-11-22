<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Rules\Time\PastTimeRule;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Time\Timezone;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeSentenceKind;
use Tests\TestCase;

/*
 * Šev 4 (ADR 0042, návrh §3.3): deterministická pravidla nad strukturovanou hodnotou pilotních
 * modulů, přes stabilizátor nad posloupností změn. Okno běží 3. 11. 2026 v 10:30 v Praze
 * ({@see DictationRun::context()}); text přepisu pravidla nečtou.
 */

uses(TestCase::class);

/** Okno s jednou změnou slotu `$slot` druhu `$kind`; vrátí slot po okně. */
function afterWindow(string $kind, string $slot, SlotValue $value): Slot
{
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('zítra ve tři u Nováka');
    $run->apply(new Delta($kind, [SlotChange::set($slot, $value)]));

    return $run->block()->slot($slot);
}

/** Okno s jedním novým řádkem druhu `$kind`; vrátí pole `$field` řádku `r1` po okně. */
function afterRow(string $kind, string $field, SlotValue $value): Slot
{
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('dvě hodiny práce');
    $run->apply(new Delta($kind, newRows: [new NewRow('t1', [$field => $value])]));

    return $run->block()->slot(RowSlot::key('r1', $field));
}

function timeValue(string $day, string $time): SlotValue
{
    return new SlotValue(['kind' => 'time', 'day' => $day, 'time' => $time]);
}

function dayValue(string $day): SlotValue
{
    return new SlotValue(['kind' => 'day', 'day' => $day]);
}

function quantityValue(int|float $value): SlotValue
{
    return new SlotValue(['kind' => 'number', 'value' => $value]);
}

function priceValue(string $relation): SlotValue
{
    return new SlotValue(['kind' => 'price', 'amount' => 800, 'relation' => $relation]);
}

test('čas termínu 0:00–5:59 je nejasný s možnostmi v noci a odpoledne, v začátku i konci', function (string $slot, string $time, string $question, string $afternoon) {
    $after = afterWindow('appointment', $slot, timeValue('2026-11-04', $time));

    expect($after->state)->toBe(SlotState::Unclear)
        ->and($after->value)->toEqual(timeValue('2026-11-04', $time))
        ->and($after->question?->text)->toBe($question)
        ->and($after->question?->options)->toEqual([timeValue('2026-11-04', $time), timeValue('2026-11-04', $afternoon)]);
})->with(['začátek' => 'time', 'konec' => 'end'])->with([
    'půlnoc' => ['00:00', 'Je to 0:00 v noci, nebo 12:00?', '12:00'],
    'tři ráno' => ['03:00', 'Je to 3:00 v noci, nebo 15:00?', '15:00'],
    'poslední noční minuta' => ['05:59', 'Je to 5:59 v noci, nebo 17:59?', '17:59'],
]);

test('noční čas dnes, který už byl: nabídne jen odpoledne', function () {
    $slot = afterWindow('appointment', 'time', timeValue('2026-11-03', '03:00'));

    expect($slot->question?->text)->toBe('Má to být 15:00?')
        ->and($slot->question?->options)->toEqual([timeValue('2026-11-03', '15:00')]);
});

test('noční čas, kdy je pryč i odpoledne: žádná možnost v minulosti, ptá se minulost', function () {
    $slot = afterWindow('appointment', 'time', timeValue('2026-11-02', '00:30'));

    expect($slot->state)->toBe(SlotState::Unclear)
        ->and($slot->question?->text)->toBe('Pondělí 2. 11. v 0:30 je už pryč. Na kdy to mám dát?')
        ->and($slot->question?->options)->toBe([]);
});

test('čas termínu od 6:00 v budoucnu je kandidát', function (string $day, string $time) {
    expect(afterWindow('appointment', 'time', timeValue($day, $time))->state)->toBe(SlotState::Candidate);
})->with([
    'šest ráno zítra' => ['2026-11-04', '06:00'],
    'dnes za chvíli' => ['2026-11-03', '10:31'],
    'konec dne' => ['2026-11-03', '23:59'],
]);

test('čas termínu v minulosti je nejasný; minulost se počítá v pásmu firmy', function (string $day, string $time) {
    $slot = afterWindow('appointment', 'time', timeValue($day, $time));

    expect($slot->state)->toBe(SlotState::Unclear)
        ->and($slot->question?->text)->toEndWith('je už pryč. Na kdy to mám dát?');
})->with([
    // 10:00 v Praze je 9:00 UTC, tedy před oknem (9:30 UTC), i když 10:00 UTC by bylo po něm.
    'dnes ráno v čase firmy' => ['2026-11-03', '10:00'],
    'včera' => ['2026-11-02', '14:00'],
]);

test('otázka na čas v minulosti říká den i čas česky', function () {
    expect(afterWindow('appointment', 'time', timeValue('2026-11-02', '14:00'))->question?->text)
        ->toBe('Pondělí 2. 11. ve 14:00 je už pryč. Na kdy to mám dát?');
});

test('den bez času od dneška dál je kandidát, v začátku i konci', function (string $slot, string $day) {
    expect(afterWindow('appointment', $slot, dayValue($day))->state)->toBe(SlotState::Candidate);
})->with(['začátek' => 'time', 'konec' => 'end'])->with(['dnes' => '2026-11-03', 'zítra' => '2026-11-04']);

test('den bez času před dneškem firmy je nejasný a otázka říká den česky', function (string $slot) {
    $after = afterWindow('appointment', $slot, dayValue('2026-11-02'));

    expect($after->state)->toBe(SlotState::Unclear)
        ->and($after->question?->text)->toBe('Pondělí 2. 11. už bylo. Na kdy to mám dát?');
})->with(['začátek' => 'time', 'konec' => 'end']);

test('den nebo čas, který nejde přečíst, je nejasný', function (SlotValue $value) {
    $slot = afterWindow('appointment', 'time', $value);

    expect($slot->state)->toBe(SlotState::Unclear)
        ->and($slot->question?->text)->toBe('Na kdy přesně to mám dát?');
})->with([
    'den slovem' => fn () => timeValue('zítra', '15:00'),
    'neexistující den' => fn () => timeValue('2026-02-30', '15:00'),
    'čas bez minut' => fn () => timeValue('2026-11-04', '15'),
    'samotný den slovem' => fn () => dayValue('zítra'),
]);

/*
 * Minulost ve dnech změny času (L1): přes šev s druhem věty, který skládá jen PastTimeRule.
 * Podzim: 2026-10-25 02:30 v Praze nastane dvakrát (0:30 a 1:30 UTC); pryč je až po druhém.
 * Jaro: 2026-03-29 02:30 neexistuje a přichytí se k přechodu (1:00 UTC).
 */
test('čas ve dnech změny času je pryč až po posledním výskytu', function (string $day, string $now, SlotState $state) {
    $kind = new FakeSentenceKind('past', ['time'], [], ['time' => [new PastTimeRule]], ['time']);
    $run = new DictationRun($kind);
    $run->segment('v půl třetí');
    $run->apply(
        new Delta('past', [SlotChange::set('time', timeValue($day, '02:30'))]),
        new ValueContext(new DateTimeImmutable($now), Timezone::fromName('Europe/Prague')),
    );

    expect($run->block()->slot('time')->state)->toBe($state);
})->with([
    'podzim, mezi výskyty' => ['2026-10-25', '2026-10-25T01:00:00Z', SlotState::Candidate],
    'podzim, po druhém výskytu' => ['2026-10-25', '2026-10-25T01:45:00Z', SlotState::Unclear],
    'jaro, před přechodem' => ['2026-03-29', '2026-03-29T00:59:00Z', SlotState::Candidate],
    'jaro, po přechodu' => ['2026-03-29', '2026-03-29T01:01:00Z', SlotState::Unclear],
]);

test('množství ≤ 0 v řádku faktury je nejasné', function (int|float $value, string $question) {
    $row = afterRow('invoice', 'quantity', quantityValue($value));

    expect($row->state)->toBe(SlotState::Unclear)
        ->and($row->question?->text)->toBe($question);
})->with([
    'nula' => [0, 'Množství mi vyšlo 0. Kolik to má být?'],
    'záporné' => [-2, 'Množství mi vyšlo -2. Kolik to má být?'],
    'záporné desetinné' => [-0.5, 'Množství mi vyšlo -0,5. Kolik to má být?'],
    'desetinná čárka' => [-4.5, 'Množství mi vyšlo -4,5. Kolik to má být?'],
    'tisíce s mezerou' => [-1000.5, 'Množství mi vyšlo -1 000,5. Kolik to má být?'],
]);

test('kladné množství v řádku faktury je kandidát', function (int|float $value) {
    expect(afterRow('invoice', 'quantity', quantityValue($value))->state)->toBe(SlotState::Candidate);
})->with(['tisícina' => [0.001], 'dvě' => [2]]);

test('cena položky ceníku, která není za jednotku, je nejasná', function (string $relation) {
    $row = afterRow('item', 'price', priceValue($relation));

    expect($row->state)->toBe(SlotState::Unclear)
        ->and($row->question?->text)->toBe('Kolik to dělá za jednotku?');
})->with(['za celý řádek' => 'per_line', 'nejasná' => 'unclear']);

test('cena položky ceníku za jednotku je kandidát', function () {
    expect(afterRow('item', 'price', priceValue('per_unit'))->state)->toBe(SlotState::Candidate);
});

test('cena řádku faktury mimo vztah za jednotku a za celý řádek je nejasná s oběma možnostmi', function (SlotValue $price) {
    $row = afterRow('invoice', 'price', $price);

    expect($row->state)->toBe(SlotState::Unclear)
        ->and($row->question?->text)->toBe('Je ta cena za jednotku, nebo za celý řádek?')
        ->and($row->question?->options)->toEqual([priceValue('per_unit'), priceValue('per_line')]);
})->with([
    'nejasný vztah' => [fn () => priceValue('unclear')],
    'neznámý vztah' => [fn () => priceValue('per_metre')],
    'bez pole vztahu' => [fn () => new SlotValue(['kind' => 'price', 'amount' => 800])],
]);

test('cena řádku faktury za jednotku i za celý řádek je kandidát', function (string $relation) {
    expect(afterRow('invoice', 'price', priceValue($relation))->state)->toBe(SlotState::Candidate);
})->with(['per_unit', 'per_line']);

test('pravidla patří jen svým druhům a polím', function () {
    expect(afterRow('invoice', 'price', priceValue('per_line'))->state)->toBe(SlotState::Candidate)
        ->and(afterWindow('appointment', 'who', new SlotValue(['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák']))->state)->toBe(SlotState::Candidate)
        ->and(afterWindow('appointment', 'about', new SlotValue(['kind' => 'text', 'said' => 've tři ráno']))->state)->toBe(SlotState::Candidate);
});
