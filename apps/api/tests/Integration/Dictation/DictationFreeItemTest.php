<?php

use App\Domain\Crystallization\Sentences\Item\ItemSentence;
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

it('volná položka s jednotkou a cenou za jednotku je nepotvrzená položka a návrh „Uložit do ceníku?“ s výchozí sazbou', function (bool $payer, ?string $vatCode) {
    PriceList::run($this->company, new RunStatement('update companies set vat_payer = ? where id = ?', [$payer ? 'true' : 'false', $this->companyId]));

    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow()]);
    $items = PriceList::all($this->companyId);
    $proposal = Proposals::load($this->company, (string) $finished->json('proposal_ids.0'));

    expect($finished->json('proposal_ids'))->toHaveCount(1)
        ->and($items)->toHaveCount(1)
        ->and($items[0])->name->toBe('baterie')->unit->value->toBe('piece')->unit_price->toBe(140000)->vat_code->toBe($vatCode)
        ->state->toBe(PriceListItemState::Unconfirmed)->origin->toBe(PriceListItemOrigin::Dictation)->version->toBe(1)
        ->and($proposal)->subject_id->toBe(strtolower($this->userId))->requires_signature->toBeTrue()
        ->and($proposal->payload['command'])->toEqual(['type' => 'confirm_price_list_item', 'input' => ['item_id' => $items[0]->id, 'expected_version' => 1, 'vat_code' => $vatCode]]);
})->with(['neplátce' => [false, null], 'plátce' => [true, 'standard']]);

it('souhlas s podpisem položku z diktátu potvrdí; do té doby z ní ceník nepočítá', function () {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow()]);
    $proposal = Proposals::load($this->company, (string) $finished->json('proposal_ids.0'));
    $id = PriceList::all($this->companyId)[0]->id;

    expect(CompanyContext::run($this->companyId, fn () => PriceListItem::confirmed()->count()))->toBe(0);

    Proposals::answer($this->company, $this->userId, $proposal->id, ['decision' => 'approve'], new DeviceSignature($proposal->payload_hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();

    expect(PriceList::load($this->company, $id)->state)->toBe(PriceListItemState::Confirmed);
});

it('cena za celý řádek, řádek bez jednotky nebo bez ceny položku ani návrh nedá', function (array $overrides) {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow($overrides)]);

    expect($finished->json('proposal_ids'))->toBe([])
        ->and(PriceList::all($this->companyId))->toBe([]);
})->with([
    'cena za celý řádek' => [['price' => P::price(280000, 'per_line')]],
    'bez jednotky' => [['unit' => null]],
    'bez ceny' => [['price' => null]],
]);

it('položka se stejným názvem a jednotkou už v ceníku: kartu dostane jen nepotvrzená se stejnou cenou, nová nevznikne', function (int $price, bool $confirmed, bool $card) {
    $existing = (string) PriceList::add($this->company, 'baterie', 'piece', $price)->data['item_id'];
    if ($confirmed) {
        PriceList::confirm($this->company, $existing);
    }

    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow()]);

    expect(array_map(fn (PriceListItem $item) => $item->id, PriceList::all($this->companyId)))->toBe([$existing])
        ->and(array_map(fn (string $id) => Proposals::load($this->company, $id)->payload['command'], $finished->json('proposal_ids')))
        ->toEqual($card ? [['type' => 'confirm_price_list_item', 'input' => ['item_id' => $existing, 'expected_version' => 1, 'vat_code' => null]]] : []);
})->with([
    'nepotvrzená se stejnou cenou' => [140000, false, true],
    'nepotvrzená s jinou cenou' => [90000, false, false],
    'potvrzená se stejnou cenou' => [140000, true, false],
]);

it('karta na existující nepotvrzenou položku nese její verzi a sazbu, ne výchozí', function () {
    PriceList::run($this->company, new RunStatement('update companies set vat_payer = true where id = ?', [$this->companyId]));
    $existing = (string) PriceList::add($this->company, 'baterie', 'piece', 90000, 'reduced')->data['item_id'];
    expect(PriceList::changePrice($this->company, $existing, 140000, version: 1)->data['version'] ?? null)->toBe(2);

    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow()]);

    expect(Proposals::load($this->company, (string) $finished->json('proposal_ids.0'))->payload['command'])
        ->toEqual(['type' => 'confirm_price_list_item', 'input' => ['item_id' => $existing, 'expected_version' => 2, 'vat_code' => 'reduced']]);
});

it('zápis volné položky vznikne jen z ceny za jednotku: cena za řádek ani nejasná zápis nedá', function (string $relation) {
    $block = P::block(['r1' => ItemDictations::freeRow(['price' => P::price(140000, $relation)])], ItemSentence::NAME);

    expect(CompanyContext::run($this->companyId, fn () => app(ItemSentence::class)->writes($block)))->toBe([]);
})->with(['za řádek' => ['per_line'], 'nejasná' => ['unclear']]);

it('dva řádky se stejnou volnou položkou dají jednu položku a jednu kartu s cenou prvního řádku', function (int $secondPrice) {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow(), ItemDictations::freeRow(['price' => P::price($secondPrice)])]);
    $items = PriceList::all($this->companyId);

    expect($items)->toHaveCount(1)
        ->and($items[0]->unit_price)->toBe(140000)
        ->and($finished->json('proposal_ids'))->toHaveCount(1)
        ->and(Proposals::load($this->company, (string) $finished->json('proposal_ids.0'))->idempotency_key)->toBe("dictation:{$finished->json('id')}:proposal:r1");
})->with(['stejná cena' => [140000], 'jiná cena' => [150000]]);

it('zápis odmítnutý na mezích (název bez písmene) neshodí ostatní řádky ani jejich karty', function () {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow(['item' => P::free('—')]), ItemDictations::freeRow(['item' => P::free('přechodka')])]);

    expect(array_map(fn (PriceListItem $item) => $item->name, PriceList::all($this->companyId)))->toBe(['přechodka'])
        ->and($finished->json('proposal_ids'))->toHaveCount(1);
});

it('opakovaný konec položku ani návrh nezdvojí', function () {
    $finished = ItemDictations::finished($this, $this->token, $this->companyId, [ItemDictations::freeRow(), ItemDictations::freeRow(['item' => P::free('přechodka')])]);

    $again = DictationApi::finish($this, $this->token, $this->companyId, (string) $finished->json('id'))->assertOk();

    expect($again->json('proposal_ids'))->toBe($finished->json('proposal_ids'))->toHaveCount(2)
        ->and(PriceList::all($this->companyId))->toHaveCount(2)
        ->and(CompanyContext::run($this->companyId, fn () => Proposal::query()->count()))->toBe(2);
});
