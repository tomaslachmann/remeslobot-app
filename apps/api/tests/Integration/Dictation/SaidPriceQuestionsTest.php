<?php

use App\Domain\Crystallization\Sentences\Item\ItemSentence;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\PreviewBlocks as P;
use Tests\Support\PriceList;

/*
 * Otázky k řečené ceně nad hotovým blokem položky ceníku (#1162, návrh §3.4,
 * `ItemSentence::blockQuestions`): kdy se „Kterou cenu?“ zeptá a kdy ne. Řádek s nejasnou položkou
 * nebo jednotkou čeká na svou otázku, položka mimo potvrzený ceník ani zvolená cena se neporovnává. Slot, na který
 * se už ptá nejasnost, druhou otázku nedostane ve `FinalQuestions` (#1147). Ceník je skutečný,
 * čte se ve firmě z kontextu.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Dvořák podlahy');
    PriceList::acceptSignatures();
    $this->confirmed = PriceList::confirmedItem($this->company);
    $this->unconfirmed = PriceList::item($this->company, 'Lišty', 4000);
});

/**
 * @param  array<string, array<string, array<string, mixed>>>  $rows
 * @param  list<string>  $unclear
 * @return list<SlotQuestion>
 */
function saidPriceQuestions(object $test, array $rows, array $unclear = []): array
{
    return CompanyContext::run($test->company->id, fn () => app(ItemSentence::class)->blockQuestions(P::block($rows, ItemSentence::NAME, $unclear)));
}

it('řečená cena jiná než potvrzený ceník je otázka se třemi možnostmi; řádek se stejnou cenou otázku nemá', function () {
    $questions = saidPriceQuestions($this, [
        'r1' => ['item' => P::listed($this->confirmed), 'price' => P::price(38000)],
        'r2' => ['item' => P::listed($this->confirmed), 'price' => P::price(35000)],
    ]);

    expect(array_map(fn (SlotQuestion $question) => $question->slot, $questions))->toBe(['rows[r1].price'])
        ->and($questions[0]->options)->toHaveCount(3);
});

it('kdy se na řečenou cenu neptá', function (Closure $row, array $unclear) {
    expect(saidPriceQuestions($this, ['r1' => $row($this)], $unclear))->toBe([]);
})->with([
    'položka je nejasná' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'price' => P::price(38000)], ['rows[r1].item']],
    'jednotka je nejasná' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'unit' => P::unit('square_metre'), 'price' => P::price(38000)], ['rows[r1].unit']],
    'položka mimo potvrzený ceník' => [fn (object $test) => ['item' => P::listed($test->unconfirmed), 'price' => P::price(4500)], []],
    'cena zvolená jednorázově' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'price' => ['origin' => 'said'] + P::price(38000)], []],
    'cena za řádek' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'price' => P::price(38000, 'per_line')], []],
    'jiná jednotka' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'unit' => P::unit('piece'), 'price' => P::price(38000)], []],
    'volná položka' => [fn (object $test) => ['item' => P::free(), 'price' => P::price(38000)], []],
]);
