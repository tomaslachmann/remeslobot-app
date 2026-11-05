<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Questions\CorrectionQuestion;
use Tests\TestCase;

/*
 * Otázka na opravu se dvěma sloty (#268, review 2 PR #466): sloty v řádcích se rozliší řádkem,
 * nabízejí se jen sloty aktuálního druhu věty a s jediným slotem se volba nenabízí.
 */

uses(TestCase::class);

/**
 * Otevřená oprava se sloty `$slots` a citací `$quote`.
 *
 * @param  non-empty-list<string>  $slots
 */
function openCorrection(array $slots, ?string $quote = 'ne, tři'): OpenCorrection
{
    return new OpenCorrection($slots, 's3', 0, 7, $quote, array_map(fn (string $slot) => ['slot' => $slot, 'value' => null, 'cleared' => false], $slots));
}

/** Faktura se dvěma řádky; u prvního řemeslník řekl položku, u druhého jen množství. */
function twoRowInvoice(): Block
{
    return new Block([
        Slot::empty(RowSlot::key('r1', 'item'))->changed(new SlotValue(['kind' => 'free_item', 'said_name' => 'vinyl'])),
        Slot::empty(RowSlot::key('r1', 'quantity'))->changed(new SlotValue(['kind' => 'number', 'value' => 2])),
        Slot::empty(RowSlot::key('r2', 'quantity'))->changed(new SlotValue(['kind' => 'number', 'value' => 5])),
    ], ['r1', 'r2'], 'invoice');
}

function correctionQuestionOf(OpenCorrection $correction, Block $block): ?array
{
    return app(CorrectionQuestion::class)->of('Slyšela', $correction, app(SentenceKinds::class)->get((string) $block->sentenceKind)->slots(), $block);
}

it('oprava přes dva řádky rozliší řádek položkou, kterou řemeslník řekl, jinak pořadím', function () {
    $question = correctionQuestionOf(openCorrection([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')]), twoRowInvoice());

    expect($question['question'])->toBe('Slyšela jsem „ne, tři“, ale nevím, čeho se to týká. Mám změnit množství u položky vinyl, nebo množství na 2. řádku?')
        ->and(array_column($question['options'], 'slot'))->toBe([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')]);
});

it('položku řádku pojmenuje pořadím, ne sama sebou', function () {
    $question = correctionQuestionOf(openCorrection([RowSlot::key('r1', 'item'), RowSlot::key('r2', 'quantity')]), twoRowInvoice());

    expect($question['question'])->toEndWith('Mám změnit položku na 1. řádku, nebo množství na 2. řádku?');
});

it('nabídne jen sloty aktuálního druhu věty', function () {
    $block = new Block([], [], 'appointment');

    $question = correctionQuestionOf(openCorrection(['who', RowSlot::key('r1', 'quantity'), 'about']), $block);

    expect($question['slots'])->toBe(['who', 'about'])
        ->and($question['question'])->toEndWith('Mám změnit komu, nebo k čemu?');
});

it('zbude-li jediný slot druhu věty, volbu nenabízí a zeptá se, jestli ho změnit', function () {
    $question = correctionQuestionOf(openCorrection(['who', RowSlot::key('r1', 'quantity')]), new Block([], [], 'appointment'));

    expect($question)->toBe([
        'slots' => ['who'],
        'question' => 'Slyšela jsem „ne, tři“. Mám podle toho změnit komu?',
        'options' => [],
        'correction' => ['segment_id' => 's3', 'from' => 0, 'to' => 7],
    ]);
});

it('bez platného rozsahu se zeptá bez citace, řemeslník o opravu nepřijde', function () {
    $block = new Block([], [], 'appointment');

    expect(correctionQuestionOf(openCorrection(['who', 'about'], null), $block)['question'])
        ->toBe('Slyšela jsem opravu, ale nevím, čeho se týká. Mám změnit komu, nebo k čemu?')
        ->and(correctionQuestionOf(openCorrection(['who', 'quantity'], null), $block)['question'])
        ->toBe('Slyšela jsem opravu. Mám podle ní změnit komu?');
});

it('opravu bez slotu aktuálního druhu věty se neptá', function () {
    expect(correctionQuestionOf(openCorrection(['quantity', 'price']), new Block([], [], 'appointment')))->toBeNull();
});

/** Faktura se dvěma řádky, u každého položka `$first` a `$second`. */
function invoiceWithItems(array $first, array $second): Block
{
    return new Block([
        Slot::empty(RowSlot::key('r1', 'item'))->changed(new SlotValue($first)),
        Slot::empty(RowSlot::key('r2', 'item'))->changed(new SlotValue($second)),
    ], ['r1', 'r2'], 'invoice');
}

it('dva řádky se stejnou položkou rozliší pořadím', function () {
    $block = invoiceWithItems(['kind' => 'free_item', 'said_name' => 'práce'], ['kind' => 'free_item', 'said_name' => 'práce']);

    $question = correctionQuestionOf(openCorrection([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')]), $block);

    expect($question['question'])->toEndWith('Mám změnit množství na 1. řádku, nebo množství na 2. řádku?');
});

it('položka ceníku pojmenuje řádek, prázdné řečené jméno ne', function () {
    $block = invoiceWithItems(['kind' => 'item', 'item_id' => 'i1', 'said_name' => 'lišty'], ['kind' => 'item', 'item_id' => 'i2', 'said_name' => ' ']);

    $question = correctionQuestionOf(openCorrection([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')]), $block);

    expect($question['question'])->toEndWith('Mám změnit množství u položky lišty, nebo množství na 2. řádku?');
});

it('hodnota, která řádek nepojmenuje, jméno nedá ani s polem said_name', function () {
    $block = new Block([Slot::empty(RowSlot::key('r1', 'unit'))->changed(new SlotValue(['kind' => 'unit', 'said_name' => 'metr']))], ['r1'], 'invoice');

    $question = correctionQuestionOf(openCorrection([RowSlot::key('r1', 'quantity'), 'who']), $block);

    expect($question['question'])->toEndWith('Mám změnit množství na 1. řádku, nebo komu?');
});

it('otázka opravy odkazuje na úsek opravy', function () {
    expect(correctionQuestionOf(openCorrection(['who', 'about']), new Block([], [], 'appointment'))['correction'])
        ->toBe(['segment_id' => 's3', 'from' => 0, 'to' => 7]);
});

it('slot řádku, který blok nemá, nenabídne a výjimku z dat od modelu nevyhodí', function () {
    $question = correctionQuestionOf(openCorrection(['who', RowSlot::key('r9', 'quantity')]), twoRowInvoice());

    expect($question['slots'] ?? null)->toBe(['who'])
        ->and($question['options'] ?? null)->toBe([]);
});

it('opravu jen s řádky mimo blok nepoloží', function () {
    expect(correctionQuestionOf(openCorrection([RowSlot::key('r9', 'quantity'), RowSlot::key('r8', 'quantity')]), twoRowInvoice()))->toBeNull();
});

it('zastaralou otázku nepoloží, když slot už má navrženou hodnotu, i s jiným pořadím klíčů', function () {
    $key = RowSlot::key('r1', 'quantity');
    $block = twoRowInvoice();
    $correction = new OpenCorrection(['who', $key], 's3', 0, 7, 'ne, tři', [
        ['slot' => 'who', 'value' => null, 'cleared' => false],
        ['slot' => $key, 'value' => ['value' => 2, 'kind' => 'number'], 'cleared' => false],
    ]);

    expect(correctionQuestionOf($correction, $block))->toBeNull();
});

it('otázku položí, když návrh se od hodnoty liší nebo návrh není', function () {
    $key = RowSlot::key('r1', 'quantity');
    $different = new OpenCorrection(['who', $key], 's3', 0, 7, 'ne, tři', [
        ['slot' => 'who', 'value' => null, 'cleared' => false],
        ['slot' => $key, 'value' => ['kind' => 'number', 'value' => 3], 'cleared' => false],
    ]);

    expect(correctionQuestionOf($different, twoRowInvoice()))->not->toBeNull()
        ->and(correctionQuestionOf(openCorrection(['who', 'rows[r1].unit']), twoRowInvoice()))->not->toBeNull();
});

it('návrh smazat je zastaralý až u prázdného slotu', function () {
    $correction = fn (string $slot) => new OpenCorrection(['who', $slot], 's3', 0, 7, 'ne, tři', [
        ['slot' => 'who', 'value' => null, 'cleared' => false],
        ['slot' => $slot, 'value' => null, 'cleared' => true],
    ]);

    expect(correctionQuestionOf($correction(RowSlot::key('r1', 'quantity')), twoRowInvoice()))->not->toBeNull()
        ->and(correctionQuestionOf($correction(RowSlot::key('r1', 'unit')), twoRowInvoice()))->toBeNull();
});
