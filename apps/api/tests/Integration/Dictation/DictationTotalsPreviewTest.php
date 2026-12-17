<?php

use App\Domain\Ai\FakeModel;
use App\Domain\PriceList\PriceListItem;
use Illuminate\Support\Facades\Log;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\Dictation\PreviewBlocks as P;
use Tests\Support\PriceList;

/*
 * Náhled částek bloku v odpovědi diktátu přes API (#115, návrh §3.3): okno i konec vrátí
 * `totals_preview` z `Totals::preview` nad ceníkem firmy. Termín a položka ceníku náhled nemají
 * (`PricedSentence`), náhled je `null`; součet mimo rozsah taky, okno přitom projde. Model je fake a cenu říká
 * v korunách (#2059), náhled ji nese v haléřích.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    PriceList::acceptSignatures();
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
});

/**
 * Nový řádek okna faktury z polí řádku.
 *
 * @param  array<string, array<string, mixed>>  $values
 * @return array<string, mixed>
 */
function previewRow(string $tmpId, array $values): array
{
    return ['tmp_id' => $tmpId, 'values' => array_map(fn (string $field, array $value) => ['field' => $field, 'value' => $value], array_keys($values), $values)];
}

it('okno i konec faktury vrátí náhled částek: řečená cena jiná než ceník platí a řádek ji nese, neznámý řádek dělá součet neúplným', function () {
    $vinyl = PriceList::confirmedItem(Companies::find($this->company));
    FakeModel::swap([
        DictationReplies::router('invoice', ['kind' => 'new_person', 'said' => 'Novák']),
        DictationReplies::invoice(['new_rows' => [
            previewRow('t1', ['item' => P::listed($vinyl), 'quantity' => P::quantity(20), 'price' => P::price(380)]),
            previewRow('t2', ['item' => P::free(), 'price' => P::price(1400, 'unclear')]),
        ]]),
        DictationReplies::invoice(),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['faktura Novák'])->assertOk();

    $window = DictationApi::window($this, $this->token, $this->company, $id, 2, ['faktura Novák', 'vinyl dvacet metrů a baterie čtrnáct set']);
    $finished = DictationApi::finish($this, $this->token, $this->company, $id);

    $expected = [
        'preview' => true,
        'complete' => false,
        'unknown_rows' => ['r2'],
        'price_basis' => 'net',
        'lines' => [['row_id' => 'r1', 'amount' => 760000, 'vat_rate_bp' => 0, 'price' => ['origin' => 'said', 'amount' => 38000, 'relation' => 'per_unit', 'list_unit_price' => 35000]]],
        'recap' => [['vat_mode' => 'non_payer', 'vat_code' => null, 'vat_rate_bp' => 0, 'base' => 760000, 'vat' => 0, 'total' => 760000]],
        'base' => 760000,
        'vat' => 0,
        'total' => 760000,
        'cash_rounding' => 0,
        'payable' => 760000,
        'notices' => [],
    ];
    expect($window->assertOk()->json('totals_preview'))->toBe($expected)
        ->and($finished->assertOk()->json('totals_preview'))->toBe($expected);
    ApiContract::matches($window, 'POST', DictationApi::WINDOW);
    ApiContract::matches($finished, 'POST', DictationApi::FINISH);
});

it('termín a blok před prvním oknem náhled nemají', function () {
    FakeModel::swap([DictationReplies::router('appointment', null)]);
    $started = DictationApi::start($this, $this->token, $this->company);
    $id = (string) $started->json('id');

    $window = DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření v pondělí']);

    expect($started->assertOk()->json())->toHaveKey('totals_preview', null)
        ->and($window->assertOk()->json())->toHaveKey('totals_preview', null);
    ApiContract::matches($window, 'POST', DictationApi::WINDOW);
});

it('blok položky ceníku náhled nemá, i když má řádky s cenou', function () {
    $vinyl = PriceList::confirmedItem(Companies::find($this->company));
    FakeModel::swap([
        DictationReplies::router('item', null),
        DictationReplies::withRows('item', ['new_rows' => [previewRow('t1', ['item' => P::listed($vinyl), 'price' => P::price(380)])]]),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['vinyl'])->assertOk();

    $window = DictationApi::window($this, $this->token, $this->company, $id, 2, ['vinyl', 'za tři sta osmdesát za metr']);

    expect($window->assertOk()->json('rows'))->toHaveCount(1)
        ->and($window->json())->toHaveKey('totals_preview', null);
});

it('součet mimo rozsah: okno projde, náhled je null a kód odmítnutí jde do logu', function () {
    Log::spy();
    FakeModel::swap([
        DictationReplies::router('invoice', ['kind' => 'new_person', 'said' => 'Novák']),
        DictationReplies::invoice(['new_rows' => [previewRow('t1', ['item' => P::free(), 'quantity' => P::quantity(2000), 'price' => P::price(intdiv(PriceListItem::MAX_PRICE, 100))])]]),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['faktura Novák'])->assertOk();

    $window = DictationApi::window($this, $this->token, $this->company, $id, 2, ['faktura Novák', 'baterie dva tisíce kusů']);

    expect($window->assertOk()->json('outcome'))->toBe('processed')
        ->and($window->json('rows'))->toHaveCount(1)
        ->and($window->json())->toHaveKey('totals_preview', null);
    Log::shouldHaveReceived('warning')->with('Náhled částek bloku nejde spočítat.', ['code' => 'amount_out_of_range'])->once();
    ApiContract::matches($window, 'POST', DictationApi::WINDOW);
});
