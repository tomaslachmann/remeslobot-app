<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\Item\ItemSentence;
use App\Domain\Crystallization\Slots\SlotState;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\PreviewBlocks as P;
use Tests\Support\PriceList;

/*
 * Kontrola řečené ceny proti ceníku (#1162, návrh §3.4) nad hotovým blokem položky ceníku: kdy se
 * „Kterou cenu?“ nezeptá. Řádek s nejasnou položkou nebo cenou čeká na svou otázku, položka mimo
 * potvrzený ceník ani zvolená cena se neporovnává. Ceník je skutečný, čte se ve firmě z kontextu.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Dvořák podlahy');
    PriceList::acceptSignatures();
    $this->confirmed = PriceList::confirmedItem($this->company);
    $this->unconfirmed = PriceList::item($this->company, 'Lišty', 4000);
});

/**
 * @param  array<string, array<string, mixed>>  $row
 * @param  list<string>  $unclear
 */
function saidPriceChecked(object $test, array $row, array $unclear = []): Block
{
    return CompanyContext::run($test->company->id, fn () => app(ItemSentence::class)->checked(P::block(['r1' => $row], ItemSentence::NAME, $unclear)));
}

it('řečená cena jiná než potvrzený ceník je nejasná; druhý řádek se stejnou cenou zůstane', function () {
    $block = CompanyContext::run($this->company->id, fn () => app(ItemSentence::class)->checked(P::block([
        'r1' => ['item' => P::listed($this->confirmed), 'price' => P::price(38000)],
        'r2' => ['item' => P::listed($this->confirmed), 'price' => P::price(35000)],
    ], ItemSentence::NAME)));

    expect($block->slot('rows[r1].price')->state)->toBe(SlotState::Unclear)
        ->and($block->slot('rows[r1].price')->question?->options)->toHaveCount(3)
        ->and($block->slot('rows[r2].price')->state)->toBe(SlotState::Candidate);
});

it('kdy se na řečenou cenu neptá', function (Closure $row, array $unclear, string $question) {
    $block = saidPriceChecked($this, $row($this), $unclear);

    expect($block->slot('rows[r1].price')->question?->text)->toBe($question === '' ? null : $question);
})->with([
    'položka je nejasná' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'price' => P::price(38000)], ['rows[r1].item'], ''],
    'cena už má jinou otázku' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'price' => P::price(38000)], ['rows[r1].price'], 'Kolik?'],
    'položka mimo potvrzený ceník' => [fn (object $test) => ['item' => P::listed($test->unconfirmed), 'price' => P::price(4500)], [], ''],
    'cena zvolená jednorázově' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'price' => ['origin' => 'said'] + P::price(38000)], [], ''],
    'cena za řádek' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'price' => P::price(38000, 'per_line')], [], ''],
    'jiná jednotka' => [fn (object $test) => ['item' => P::listed($test->confirmed), 'unit' => P::unit('piece'), 'price' => P::price(38000)], [], ''],
    'volná položka' => [fn (object $test) => ['item' => P::free(), 'price' => P::price(38000)], [], ''],
]);
