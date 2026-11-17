<?php

use App\Domain\Ai\FakeModel;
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
 * `totals_preview` z `Totals::preview` nad ceníkem firmy. Termín řádky nemá, náhled je `null`.
 * Model je fake.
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

it('okno i konec faktury vrátí náhled částek: ceník cenou ceníku, neznámý řádek dělá součet neúplným', function () {
    $vinyl = PriceList::confirmedItem(Companies::find($this->company));
    FakeModel::swap([
        DictationReplies::router('invoice', ['kind' => 'new_person', 'said' => 'Novák']),
        DictationReplies::invoice(['new_rows' => [
            previewRow('t1', ['item' => P::listed($vinyl), 'quantity' => P::quantity(20), 'price' => P::price(38000)]),
            previewRow('t2', ['item' => P::free(), 'price' => P::price(140000, 'unclear')]),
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
        'lines' => [['row_id' => 'r1', 'amount' => 700000, 'vat_rate_bp' => 0]],
        'recap' => [['vat_mode' => 'non_payer', 'vat_code' => null, 'vat_rate_bp' => 0, 'base' => 700000, 'vat' => 0, 'total' => 700000]],
        'base' => 700000,
        'vat' => 0,
        'total' => 700000,
        'cash_rounding' => 0,
        'payable' => 700000,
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
