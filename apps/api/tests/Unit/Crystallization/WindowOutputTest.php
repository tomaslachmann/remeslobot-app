<?php

use App\Domain\Ai\SchemaValidator;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use Tests\Support\Crystallization\DictationRun;
use Tests\TestCase;

/*
 * Převod výstupu modelu z okna na změny slotů (návrh §3.2). Každý výstup v testu nejdřív projde
 * schématem, které by model v tom okně dostal, stejně jako v portu.
 */

uses(TestCase::class);

const OUTPUT_NOVAK = ['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák'];

const OUTPUT_VINYL = ['kind' => 'item', 'item_id' => 'i1', 'said_name' => 'vinyl'];

const OUTPUT_DVORAK = ['kind' => 'new_person', 'said' => 'Dvořák'];

/**
 * Výstup okna bloku `$block` ověřený schématem z {@see WindowSchemas::next()} a převedený.
 *
 * @param  array<string, mixed>  $output
 */
function readOutput(Block $block, array $output): WindowOutput
{
    $schemas = app(WindowSchemas::class);
    $json = json_encode($output, JSON_THROW_ON_ERROR);

    expect(SchemaValidator::violations($schemas->next($block)->schema, $json))->toBe([]);

    return $schemas->read($block, json_decode($json, true, flags: JSON_THROW_ON_ERROR));
}

/**
 * Výstup `InvoiceDelta` s prázdnými seznamy, které případ nepřepíše.
 *
 * @param  array<string, mixed>  $output
 * @return array<string, mixed>
 */
function invoiceOutput(array $output): array
{
    return [...['sentence_kind' => 'invoice', 'changes' => [], 'new_rows' => [], 'corrections' => [], 'questions' => [], 'remainder' => ''], ...$output];
}

/** @return array<string, mixed> */
function numberValue(int|float $value): array
{
    return ['kind' => 'number', 'value' => $value];
}

test('Router: první okno řekne druh věty a komu', function (?array $who, array $changes) {
    $output = readOutput(new Block, ['sentence_kind' => 'appointment', 'who' => $who]);

    expect($output->delta->sentenceKind)->toBe('appointment')
        ->and($output->delta->changes)->toEqual($changes)
        ->and($output->discarded)->toBe([]);
})->with([
    'komu už řekl' => [OUTPUT_NOVAK, [SlotChange::set('who', new SlotValue(OUTPUT_NOVAK))]],
    'nový člověk, kterého kontext nezná' => [OUTPUT_DVORAK, [SlotChange::set('who', new SlotValue(OUTPUT_DVORAK))]],
    'komu ještě neřekl' => [null, []],
]);

test('Router: člověk bez id převod zahodí jako invalid_value', function (array $who) {
    $output = readOutput(new Block, ['sentence_kind' => 'invoice', 'who' => $who]);

    expect($output->delta->changes)->toBe([])
        ->and($output->discarded)->toEqual([new DiscardedEntry('who', DiscardReason::InvalidValue)]);
})->with([
    'prázdné id' => [['kind' => 'person', 'person_id' => '', 'said' => 'Novák']],
    'id z mezer' => [['kind' => 'person', 'person_id' => '  ', 'said' => 'Novák']],
    'nový člověk bez jména' => [['kind' => 'new_person', 'said' => '']],
]);

test('hodnota, kterou její druh neuzná, se zahodí jako invalid_value ve změnách, řádcích i možnostech', function () {
    $emptyItem = ['kind' => 'item', 'item_id' => '', 'said_name' => 'vinyl'];
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'changes' => [['slot' => 'who', 'value' => ['kind' => 'person', 'person_id' => '', 'said' => 'Novák']]],
        'new_rows' => [['tmp_id' => 't1', 'values' => [['field' => 'item', 'value' => $emptyItem], ['field' => 'quantity', 'value' => numberValue(2)]]]],
        'questions' => [['slot' => 'who', 'question' => 'Novák, nebo Dvořák?', 'options' => [OUTPUT_DVORAK, ['kind' => 'new_person', 'said' => ' ']]]],
    ]));

    expect($output->delta->changes)->toBe([])
        ->and($output->delta->newRows)->toEqual([new NewRow('t1', ['quantity' => new SlotValue(numberValue(2))])])
        ->and($output->delta->questions)->toEqual([new SlotQuestion('who', 'Novák, nebo Dvořák?', [new SlotValue(OUTPUT_DVORAK)])])
        ->and(array_map(fn (DiscardedEntry $entry) => $entry->slot.':'.$entry->reason->value, $output->discarded))->toBe([
            'who:invalid_value',
            'who:invalid_value',
            RowSlot::newRowKey('t1', 'item').':invalid_value',
        ]);
});

test('změny: hodnota, nebo smazání slotu', function () {
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'changes' => [
            ['slot' => 'who', 'value' => OUTPUT_NOVAK],
            ['slot' => RowSlot::key('r1', 'quantity'), 'value' => ['kind' => 'clear']],
        ],
        'remainder' => 'a zavolej mu',
    ]));

    expect($output->delta->changes)->toEqual([
        SlotChange::set('who', new SlotValue(OUTPUT_NOVAK)),
        SlotChange::clear(RowSlot::key('r1', 'quantity')),
    ])->and($output->remainder)->toBe('a zavolej mu');
});

test('nový řádek nese tmp_id od modelu a hodnoty polí; row_id nepřiděluje převod', function () {
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'new_rows' => [['tmp_id' => 't1', 'values' => [
            ['field' => 'item', 'value' => OUTPUT_VINYL],
            ['field' => 'quantity', 'value' => numberValue(20)],
            ['field' => 'unit', 'value' => ['kind' => 'clear']],
        ]]],
        'questions' => [['slot' => RowSlot::newRowKey('t1', 'quantity'), 'question' => 'Dvě, nebo tři?', 'options' => [numberValue(2), numberValue(3), ['kind' => 'clear']]]],
    ]));

    expect($output->delta->newRows)->toEqual([new NewRow('t1', ['item' => new SlotValue(OUTPUT_VINYL), 'quantity' => new SlotValue(numberValue(20))])])
        ->and($output->delta->questions)->toEqual([new SlotQuestion(RowSlot::newRowKey('t1', 'quantity'), 'Dvě, nebo tři?', [new SlotValue(numberValue(2)), new SlotValue(numberValue(3))])])
        ->and($output->discarded)->toBe([]);
});

test('nový řádek bez tmp_id převod zahodí jako neznámý řádek', function () {
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'new_rows' => [
            ['tmp_id' => '', 'values' => [['field' => 'quantity', 'value' => numberValue(2)]]],
            ['tmp_id' => 't2', 'values' => []],
        ],
    ]));

    expect($output->delta->newRows)->toEqual([new NewRow('t2')])
        ->and($output->discarded)->toEqual([new DiscardedEntry(RowSlot::newRowKey('', 'quantity'), DiscardReason::UnknownRow)]);
});

test('pole nového řádku uvedené dvakrát je rozpor a převod ho zahodí', function () {
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'new_rows' => [['tmp_id' => 't1', 'values' => [
            ['field' => 'quantity', 'value' => numberValue(2)],
            ['field' => 'item', 'value' => OUTPUT_VINYL],
            ['field' => 'quantity', 'value' => numberValue(3)],
        ]]],
    ]));

    expect($output->delta->newRows)->toEqual([new NewRow('t1', ['item' => new SlotValue(OUTPUT_VINYL)])])
        ->and($output->discarded)->toEqual([new DiscardedEntry(RowSlot::newRowKey('t1', 'quantity'), DiscardReason::ConflictingEntries)]);
});

test('oprava jednoho slotu je segment_id a rozsah', function () {
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'corrections' => [['slots' => ['who'], 'segment_id' => 's3', 'from' => 4, 'to' => 10]],
    ]));

    expect($output->delta->corrections)->toEqual([new SlotCorrection('who', 's3', 4, 10)])
        ->and($output->discarded)->toBe([]);
});

test('oprava, která jmenuje týž slot dvakrát, je oprava jednoho slotu', function () {
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'corrections' => [['slots' => ['who', 'who'], 'segment_id' => 's3', 'from' => 4, 'to' => 10]],
    ]));

    expect($output->delta->corrections)->toEqual([new SlotCorrection('who', 's3', 4, 10)])
        ->and($output->discarded)->toBe([]);
});

test('oprava, která jmenuje dva sloty, se zahodí, jednou za každý slot', function () {
    $output = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'corrections' => [
            ['slots' => ['who', RowSlot::key('r1', 'quantity')], 'segment_id' => 's3', 'from' => 0, 'to' => 5],
            ['slots' => [], 'segment_id' => 's3', 'from' => 0, 'to' => 5],
        ],
    ]));

    expect($output->delta->corrections)->toBe([])
        ->and($output->discarded)->toEqual([
            new DiscardedEntry('who', DiscardReason::CorrectionMultipleSlots),
            new DiscardedEntry(RowSlot::key('r1', 'quantity'), DiscardReason::CorrectionMultipleSlots),
        ]);
});

test('výstup mimo schéma druhu port odmítne: nové řádky termín nemá, volitelné pole chybí', function () {
    $schemas = app(WindowSchemas::class);
    $appointment = $schemas->next(new Block(sentenceKind: 'appointment'))->schema;
    $withRows = ['sentence_kind' => 'appointment', 'changes' => [], 'new_rows' => [], 'corrections' => [], 'questions' => [], 'remainder' => ''];
    $withoutRemainder = invoiceOutput([]);
    unset($withoutRemainder['remainder']);

    expect(SchemaValidator::violations($appointment, (string) json_encode($withRows)))->not->toBe([])
        ->and(SchemaValidator::violations($schemas->next(new Block(sentenceKind: 'invoice'))->schema, (string) json_encode($withoutRemainder)))->not->toBe([])
        ->and(SchemaValidator::violations($schemas->next(new Block)->schema, (string) json_encode(['sentence_kind' => 'quote', 'who' => null])))->not->toBe([]);
});

/*
 * Pořadí kontrol je v `changes`, `new_rows` i `questions` stejné: nejdřív rozpor, pak druh a platnost hodnoty.
 * Okno projde převodem i stabilizátorem a zahozené jsou jen jako `conflicting_entries`.
 */
test('slot uvedený dvakrát je rozpor, i když jedna hodnota je cizího druhu nebo neplatná', function (array $output, string $slot) {
    $read = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput($output));
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('Novákovi faktura');
    $result = $run->apply($read->delta);

    expect(DictationRun::reasons([...$read->discarded, ...$result->discarded]))->toBe([$slot.':conflicting_entries'])
        ->and($result->block->slot('who')->value)->toBeNull();
})->with([
    'cizí druh ve changes' => [['changes' => [['slot' => 'who', 'value' => numberValue(2)], ['slot' => 'who', 'value' => OUTPUT_NOVAK]]], 'who'],
    'neplatná hodnota ve changes' => [['changes' => [['slot' => 'who', 'value' => ['kind' => 'person', 'person_id' => '', 'said' => 'Novák']], ['slot' => 'who', 'value' => OUTPUT_NOVAK]]], 'who'],
    'cizí druh v new_rows' => [['new_rows' => [['tmp_id' => 't1', 'values' => [
        ['field' => 'quantity', 'value' => ['kind' => 'price', 'amount' => 800, 'relation' => 'per_unit']],
        ['field' => 'quantity', 'value' => numberValue(2)],
    ]]]], RowSlot::newRowKey('t1', 'quantity')],
    'neplatná hodnota v new_rows' => [['new_rows' => [['tmp_id' => 't1', 'values' => [
        ['field' => 'item', 'value' => ['kind' => 'item', 'item_id' => '', 'said_name' => 'vinyl']],
        ['field' => 'item', 'value' => OUTPUT_VINYL],
    ]]]], RowSlot::newRowKey('t1', 'item')],
    'cizí druh v možnostech questions' => [['questions' => [
        ['slot' => 'who', 'question' => 'Komu?', 'options' => [numberValue(2)]],
        ['slot' => 'who', 'question' => 'Novákovi?', 'options' => [OUTPUT_NOVAK]],
    ]], 'who'],
    'neplatná hodnota v možnostech questions' => [['questions' => [
        ['slot' => 'who', 'question' => 'Komu?', 'options' => [['kind' => 'person', 'person_id' => '', 'said' => 'Novák']]],
        ['slot' => 'who', 'question' => 'Novákovi?', 'options' => [OUTPUT_NOVAK]],
    ]], 'who'],
]);

/** @return array<string, mixed> */
function priceOutput(int|float $amount): array
{
    return ['kind' => 'price', 'amount' => $amount, 'relation' => 'per_unit'];
}

/*
 * Cena od modelu je číslo v korunách (`MoneyInput`, #2059); blok ji drží v haléřích. Převod je jednou, na čtení
 * výstupu, ve změně, v novém řádku i v možnosti otázky.
 */
test('cenu v korunách od modelu blok drží v haléřích', function (int|float $said, int $stored) {
    $key = RowSlot::key('r1', 'price');
    $read = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'changes' => [['slot' => $key, 'value' => priceOutput($said)]],
        'new_rows' => [['tmp_id' => 't1', 'values' => [['field' => 'price', 'value' => priceOutput($said)]]]],
        'questions' => [['slot' => RowSlot::key('r2', 'price'), 'question' => 'Za kus?', 'options' => [priceOutput($said)]]],
    ]));

    expect($read->delta->changes)->toEqual([SlotChange::set($key, new SlotValue(priceOutput($stored)))])
        ->and($read->delta->newRows)->toEqual([new NewRow('t1', ['price' => new SlotValue(priceOutput($stored))])])
        ->and($read->delta->questions)->toEqual([new SlotQuestion(RowSlot::key('r2', 'price'), 'Za kus?', [new SlotValue(priceOutput($stored))])])
        ->and([$read->delta->changes[0]->value?->data, $read->delta->newRows[0]->values['price']->data, $read->delta->questions[0]->options[0]->data])->toBe(array_fill(0, 3, priceOutput($stored)))
        ->and($read->discarded)->toBe([]);
})->with([
    'celé koruny' => [380, 38000],
    'koruny s desetinnou tečkou a nulou' => [380.0, 38000],
    'koruny s haléři' => [1200.5, 120050],
    'desetinné číslo, které se nedá zapsat přesně' => [0.29, 29],
    'nula' => [0, 0],
]);

test('cenu, kterou na haléře převést nejde, převod zahodí jako invalid_value', function (int|float $said) {
    $key = RowSlot::key('r1', 'price');
    $read = readOutput(new Block(sentenceKind: 'invoice'), invoiceOutput([
        'changes' => [['slot' => $key, 'value' => priceOutput($said)]],
        'new_rows' => [['tmp_id' => 't1', 'values' => [['field' => 'price', 'value' => priceOutput($said)]]]],
        'questions' => [['slot' => RowSlot::key('r2', 'price'), 'question' => 'Za kus?', 'options' => [priceOutput($said)]]],
    ]));

    expect($read->delta->changes)->toBe([])
        ->and($read->delta->newRows)->toEqual([new NewRow('t1', [])])
        ->and($read->delta->questions)->toEqual([new SlotQuestion(RowSlot::key('r2', 'price'), 'Za kus?', [])])
        ->and(DictationRun::reasons($read->discarded))->toEqualCanonicalizing([$key.':invalid_value', RowSlot::newRowKey('t1', 'price').':invalid_value', RowSlot::key('r2', 'price').':invalid_value']);
})->with([
    'záporná' => [-380],
    'tři desetinná místa' => [380.555],
]);
