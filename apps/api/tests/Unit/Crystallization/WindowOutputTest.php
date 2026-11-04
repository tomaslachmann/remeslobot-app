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
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use Tests\TestCase;

/*
 * Převod výstupu modelu z okna na změny slotů (návrh §3.2). Každý výstup v testu nejdřív projde
 * schématem, které by model v tom okně dostal, stejně jako v portu.
 */

uses(TestCase::class);

const OUTPUT_NOVAK = ['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák'];

const OUTPUT_VINYL = ['kind' => 'item', 'item_id' => 'i1', 'said_name' => 'vinyl'];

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
    'komu ještě neřekl' => [null, []],
]);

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
