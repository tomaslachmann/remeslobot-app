<?php

use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\ItemDictations;
use Tests\Support\Dictation\PreviewBlocks as P;
use Tests\Support\PriceList;
use Tests\Support\Proposals;

/*
 * Volná položka z diktátu položky ceníku (#1482, zakladatel 5. 11. 2026: „Zapsat a nechat potvrdit (Recommended)“):
 * při konci diktátu se zapíše jako nepotvrzená položka ceníku s výchozí sazbou firmy a ke schválení jde jen
 * „Uložit do ceníku?“. Model je fake; exekutor je konzument logu, proto se skutečným commitem.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Registr odložených příkazů zapomenout před falešným podpisem, ať ho jeho moduly dostanou.
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->company = Companies::find($this->companyId);
});

/**
 * Řádek s volnou položkou „baterie“ po 1 400 Kč za kus; `$overrides` pole nahradí, `null` ho vynechá.
 *
 * @param  array<string, array<string, mixed>|null>  $overrides
 * @return array<string, array<string, mixed>>
 */
function freeItemRow(array $overrides = []): array
{
    return array_filter([...['item' => P::free('baterie'), 'unit' => P::unit('piece'), 'price' => P::price(140000)], ...$overrides]);
}

/** @return list<PriceListItem> */
function companyPriceList(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => PriceListItem::query()->orderBy('created_at')->get()->all());
}

it('volná položka s jednotkou a cenou za jednotku je nepotvrzená položka a návrh „Uložit do ceníku?“ s výchozí sazbou', function (bool $payer, ?string $vatCode) {
    PriceList::run($this->company, new RunStatement('update companies set vat_payer = ? where id = ?', [$payer ? 'true' : 'false', $this->companyId]));

    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [freeItemRow()]);
    $items = companyPriceList($this->companyId);
    $proposal = Proposals::load($this->company, (string) $finished->json('proposal_ids.0'));

    expect($finished->json('proposal_ids'))->toHaveCount(1)
        ->and($items)->toHaveCount(1)
        ->and($items[0])->name->toBe('baterie')->unit->value->toBe('piece')->unit_price->toBe(140000)->vat_code->toBe($vatCode)
        ->state->toBe(PriceListItemState::Unconfirmed)->origin->toBe(PriceListItemOrigin::Dictation)->version->toBe(1)
        ->and($proposal)->subject_id->toBe(strtolower($this->userId))->requires_signature->toBeTrue()
        ->and($proposal->payload['command'])->toEqual(['type' => 'confirm_price_list_item', 'input' => ['item_id' => $items[0]->id, 'expected_version' => 1, 'vat_code' => $vatCode]]);
})->with(['neplátce' => [false, null], 'plátce' => [true, 'standard']]);

it('souhlas s podpisem položku z diktátu potvrdí; do té doby z ní ceník nepočítá', function () {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [freeItemRow()]);
    $proposal = Proposals::load($this->company, (string) $finished->json('proposal_ids.0'));
    $id = companyPriceList($this->companyId)[0]->id;

    expect(CompanyContext::run($this->companyId, fn () => PriceListItem::confirmed()->count()))->toBe(0);

    Proposals::answer($this->company, $this->userId, $proposal->id, ['decision' => 'approve'], new DeviceSignature($proposal->payload_hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();

    expect(PriceList::load($this->company, $id)->state)->toBe(PriceListItemState::Confirmed);
});

it('cena za celý řádek, řádek bez jednotky nebo bez ceny položku ani návrh nedá', function (array $overrides) {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [freeItemRow($overrides)]);

    expect($finished->json('proposal_ids'))->toBe([])
        ->and(companyPriceList($this->companyId))->toBe([]);
})->with([
    'cena za celý řádek' => [['price' => P::price(280000, 'per_line')]],
    'bez jednotky' => [['unit' => null]],
    'bez ceny' => [['price' => null]],
]);

it('položka se stejným názvem a jednotkou už v ceníku je: nová nevznikne ani návrh', function () {
    $existing = PriceList::add($this->company, 'baterie', 'piece', 90000)->data['item_id'] ?? null;

    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [freeItemRow()]);

    expect($finished->json('proposal_ids'))->toBe([])
        ->and(array_map(fn (PriceListItem $item) => $item->id, companyPriceList($this->companyId)))->toBe([$existing]);
});

it('opakovaný konec položku ani návrh nezdvojí', function () {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [freeItemRow(), freeItemRow(['item' => P::free('přechodka')])]);

    $again = DictationApi::finish($this, $this->token, $this->companyId, (string) $finished->json('id'))->assertOk();

    expect($again->json('proposal_ids'))->toBe($finished->json('proposal_ids'))->toHaveCount(2)
        ->and(companyPriceList($this->companyId))->toHaveCount(2)
        ->and(CompanyContext::run($this->companyId, fn () => Proposal::query()->count()))->toBe(2);
});
