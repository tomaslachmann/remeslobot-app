<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\AcceptPreviewedPrices;
use Tests\Support\Companies;
use Tests\Support\PriceList;

/*
 * Kontrola ceny proti ceníku při přijetí hotového bloku (#99, `PriceListCheck`), přes akci, která blok přijímá:
 * ceník změněný mezi náhledem a přijetím je vždy otázka s oběma cenami a akce nic nezapíše; položka, která
 * v ceníku není, je „zastaralé“. Ceník je skutečný, cenu mění akce ceníku.
 */

beforeEach(function () {
    PriceList::acceptSignatures();
    $this->company = Companies::create('Dvořák podlahy');
    $this->vinyl = PriceList::confirmedItem($this->company);
});

/** Přijme blok s cenami z náhledu `$previewed` (ID položky → cena za jednotku). */
function acceptBlock(Company $company, array $previewed): Result
{
    return PriceList::run($company, new AcceptPreviewedPrices(array_map(fn (string $id, int $price) => new PreviewedPrice($id, $price), array_keys($previewed), $previewed)));
}

function companyName(Company $company): string
{
    return CompanyContext::run($company->id, fn () => (string) Company::current()->getAttribute('name'));
}

it('když se cena neliší, akce projde beze změny', function () {
    $result = acceptBlock($this->company, [$this->vinyl => 35000]);

    expect($result->ok())->toBeTrue()
        ->and(companyName($this->company))->toBe(AcceptPreviewedPrices::WRITTEN);
});

it('blok bez položek ceníku ceník nečte a projde', function () {
    expect(acceptBlock($this->company, [])->ok())->toBeTrue();
});

it('změněná cena je otázka s oběma cenami a nic se nezapíše, i když je nová cena nižší', function (int $price, string $question) {
    PriceList::changePrice($this->company, $this->vinyl, $price);

    $result = acceptBlock($this->company, [$this->vinyl => 35000]);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->reason)->toBe($question)
        ->and($result->data)->toMatchArray(['code' => 'price_list_changed', 'changes' => [
            ['item_id' => $this->vinyl, 'previewed_unit_price' => 35000, 'unit_price' => $price, 'confirmed' => true],
        ]])
        ->and(companyName($this->company))->toBe('Dvořák podlahy');
})->with([
    'vyšší' => [38000, 'Ceník se změnil: Pokládka vinylu 350 → 380 Kč/m². Počítat novou cenou?'],
    'nižší' => [34950, 'Ceník se změnil: Pokládka vinylu 350 → 349,50 Kč/m². Počítat novou cenou?'],
]);

it('nepotvrzená položka je otázka a nic se nezapíše, i se stejnou cenou', function () {
    $draft = PriceList::item($this->company, 'Lišty', 4000);

    $result = acceptBlock($this->company, [$this->vinyl => 35000, $draft => 4000]);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->reason)->toBe('V ceníku není potvrzené: Lišty 40 Kč/m². Počítat i tak?')
        ->and($result->data['changes'])->toEqual([['item_id' => $draft, 'previewed_unit_price' => 4000, 'unit_price' => 4000, 'confirmed' => false]])
        ->and(companyName($this->company))->toBe('Dvořák podlahy');
});

it('změněná i nepotvrzená položka zároveň je jedna otázka se dvěma větami', function () {
    $draft = PriceList::item($this->company, 'Lišty', 4000);
    PriceList::changePrice($this->company, $this->vinyl, 38000);

    $result = acceptBlock($this->company, [$this->vinyl => 35000, $draft => 4000]);

    expect($result->reason)->toBe('Ceník se změnil: Pokládka vinylu 350 → 380 Kč/m². V ceníku není potvrzené: Lišty 40 Kč/m². Počítat i tak?')
        ->and(array_column($result->data['changes'], 'confirmed', 'item_id'))->toBe([$this->vinyl => true, $draft => false]);
});

it('zastaralá položka má přednost před změněnou, v obou pořadích řádků', function (bool $staleFirst) {
    PriceList::changePrice($this->company, $this->vinyl, 38000);
    $gone = '019a0000-0000-7000-8000-00000000ffff';

    $result = acceptBlock($this->company, $staleFirst ? [$gone => 4000, $this->vinyl => 35000] : [$this->vinyl => 35000, $gone => 4000]);

    expect($result->data)->toMatchArray(['code' => 'stale_price_list_item', 'item_id' => $gone]);
})->with(['zastaralá první' => true, 'změněná první' => false]);

it('víc změněných položek je jedna otázka; táž položka na dvou řádcích se neopakuje', function () {
    $strips = PriceList::confirmedItem($this->company, 'Lišty', 4000);
    PriceList::changePrice($this->company, $this->vinyl, 38000);
    PriceList::changePrice($this->company, $strips, 4500);

    $result = acceptBlock($this->company, [$this->vinyl => 35000, $strips => 4000]);
    $twice = PriceList::run($this->company, new AcceptPreviewedPrices([new PreviewedPrice($this->vinyl, 35000), new PreviewedPrice($this->vinyl, 35000)]));

    expect($result->reason)->toBe('Ceník se změnil: Pokládka vinylu 350 → 380 Kč/m², Lišty 40 → 45 Kč/m². Počítat novou cenou?')
        ->and($twice->data['changes'])->toHaveCount(1);
});

it('táž položka s různou cenou z náhledu je v otázce s každou cenou zvlášť', function () {
    PriceList::changePrice($this->company, $this->vinyl, 38000);

    $result = PriceList::run($this->company, new AcceptPreviewedPrices([new PreviewedPrice($this->vinyl, 35000), new PreviewedPrice($this->vinyl, 36000)]));

    expect($result->reason)->toBe('Ceník se změnil: Pokládka vinylu 350 → 380 Kč/m², Pokládka vinylu 360 → 380 Kč/m². Počítat novou cenou?')
        ->and(array_column($result->data['changes'], 'previewed_unit_price'))->toBe([35000, 36000]);
});

it('položka, která v ceníku firmy není, je zastaralé a nic se nezapíše', function (Closure $id) {
    $gone = $id();
    $result = acceptBlock($this->company, [$this->vinyl => 35000, $gone => 35000]);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'stale_price_list_item', 'item_id' => $gone])
        ->and(companyName($this->company))->toBe('Dvořák podlahy');
})->with([
    'neexistuje' => [fn () => '019a0000-0000-7000-8000-00000000ffff'],
    'ID není UUID' => [fn () => 'vinyl'],
    'položka jiné firmy' => [fn () => PriceList::confirmedItem(Companies::create('Cizí firma'))],
]);
