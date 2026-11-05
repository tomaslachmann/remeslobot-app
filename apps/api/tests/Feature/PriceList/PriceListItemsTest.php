<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Ceník (#25) přes šev akcí: položka z diktátu je nepotvrzená, dokud ji řemeslník nepotvrdí,
 * změna ceny je nová hodnota s původem a stará zůstává v logu. Potvrzení a změna ceny jsou změna
 * ceníku: bez podpisu zařízení neprojdou. Podpis je tady falešný, skutečné ověření má #275.
 */

beforeEach(fn () => PriceList::acceptSignatures());

function payerCompany(): Company
{
    $company = Firmy::vytvor('Hájek podlahy');
    PriceList::run($company, new RunStatement('update companies set vat_payer = true where id = ?', [$company->id]));

    return Firmy::find($company->id);
}

it('položka přidaná z diktátu je nepotvrzená, má všechna pole a událost bez názvu', function () {
    $a = Firmy::vytvor('Hájek podlahy');

    $result = PriceList::add($a, '  Pokládka vinylu ', 'square_metre', 35000, 'net');
    $item = PriceList::load($a, $result->data['item_id']);

    expect($result->ok())->toBeTrue()
        ->and($result->data['version'])->toBe(1)
        ->and($item)
        ->name->toBe('Pokládka vinylu')
        ->unit->toBe(Unit::SquareMetre)
        ->unit_price->toBe(35000)
        ->currency->toBe('CZK')
        ->price_basis->toBe('net')
        ->vat_code->toBeNull()
        ->state->toBe(PriceListItemState::Unconfirmed)
        ->origin->toBe(PriceListItemOrigin::Dictation)
        ->version->toBe(1)
        ->and(CompanyActions::events($a, 'price_list_item.'))->toEqual([[
            'type' => 'price_list_item.added',
            'aggregate_id' => $item->id,
            'payload' => ['unit' => 'square_metre', 'unit_price' => 35000, 'price_basis' => 'net', 'vat_code' => null, 'origin' => 'dictation'],
        ]]);
});

it('jednotka mimo seznam nevznikne a řemeslník dostane seznam k upřesnění', function (string $unit) {
    $a = Firmy::vytvor('Hájek podlahy');

    $result = PriceList::add($a, unit: $unit);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'unit_not_listed', 'units' => Unit::values()])
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(0);
})->with(['bm', 'kýbl', 'm²', '']);

it('neplatný vstup položku nezaloží', function (string $code, array $input) {
    $a = Firmy::vytvor('Hájek podlahy');

    $result = PriceList::add($a, ...$input);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code)
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(0);
})->with([
    'prázdný název' => ['invalid_name', ['name' => '   ']],
    'dlouhý název' => ['invalid_name', ['name' => str_repeat('š', 201)]],
    'nulová cena' => ['invalid_price', ['price' => 0]],
    'záporná cena' => ['invalid_price', ['price' => -1]],
    'základ ceny mimo registr' => ['unknown_price_basis', ['basis' => 'brutto']],
    'neplátce se sazbou' => ['vat_code_not_applicable', ['vatCode' => 'standard']],
]);

it('nejdelší povolený název projde, základ ceny s DPH taky', function () {
    $a = Firmy::vytvor('Hájek podlahy');

    $result = PriceList::add($a, str_repeat('š', 200), basis: 'gross');

    expect($result->ok())->toBeTrue()
        ->and(PriceList::load($a, $result->data['item_id'])->price_basis)->toBe('gross');
});

it('plátce potřebuje platnou sazbu', function (?string $vatCode, ?string $code) {
    $a = payerCompany();

    $result = PriceList::add($a, vatCode: $vatCode);

    expect($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe($code === null ? 1 : 0);
})->with([
    'bez sazby' => [null, 'vat_code_required'],
    'neznámá sazba' => ['super', 'vat_rate_not_found'],
    'sazba platná dnes' => ['reduced', null],
]);

it('potvrzení s podpisem položku potvrdí, posune verzi a nechá cenu i původ', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $id = PriceList::item($a);

    $result = PriceList::confirm($a, $id);

    expect($result->ok())->toBeTrue()
        ->and($result->data)->toMatchArray(['item_id' => $id, 'version' => 2])
        ->and(PriceList::load($a, $id))
        ->state->toBe(PriceListItemState::Confirmed)
        ->version->toBe(2)
        ->unit_price->toBe(35000)
        ->origin->toBe(PriceListItemOrigin::Dictation)
        ->and(CompanyActions::events($a, 'price_list_item.confirmed'))->toEqual([[
            'type' => 'price_list_item.confirmed',
            'aggregate_id' => $id,
            'payload' => ['unit_price' => 35000],
        ]]);
});

it('potvrzenou položku nejde potvrdit znovu a zastaralé potvrzení je konflikt', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    expect(PriceList::confirm($a, $id, 2))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'already_confirmed'])
        ->and(PriceList::confirm($a, $id, 1)->outcome)->toBe(Outcome::Conflict)
        ->and(PriceList::load($a, $id)->version)->toBe(2);
});

it('změna ceny potvrzené položky je nová hodnota s původem a stará zůstává v logu', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    $result = PriceList::changePrice($a, $id, 38000);

    expect($result->ok())->toBeTrue()
        ->and($result->data)->toMatchArray(['item_id' => $id, 'version' => 3, 'unit_price' => 38000])
        ->and(PriceList::load($a, $id))
        ->unit_price->toBe(38000)
        ->origin->toBe(PriceListItemOrigin::Manual)
        ->state->toBe(PriceListItemState::Confirmed)
        ->version->toBe(3)
        ->and(CompanyActions::events($a, 'price_list_item.price_changed'))->toEqual([[
            'type' => 'price_list_item.price_changed',
            'aggregate_id' => $id,
            'payload' => ['unit_price' => 38000, 'previous_unit_price' => 35000, 'origin' => 'manual', 'previous_origin' => 'dictation'],
        ]]);
});

it('změna ceny nepotvrzené položky ji nepotvrdí', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $id = PriceList::item($a);

    expect(PriceList::changePrice($a, $id, 38000, 1)->ok())->toBeTrue()
        ->and(PriceList::load($a, $id))->unit_price->toBe(38000)->state->toBe(PriceListItemState::Unconfirmed);
});

it('změnu ceny odmítne stejná i neplatná cena, zastaralá verze je konflikt, nic se nezapíše', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    expect(PriceList::changePrice($a, $id, 35000))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'price_unchanged'])
        ->and(PriceList::changePrice($a, $id, 0))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'invalid_price'])
        ->and(PriceList::changePrice($a, $id, 38000, 1)->outcome)->toBe(Outcome::Conflict)
        ->and(PriceList::load($a, $id))->unit_price->toBe(35000)->version->toBe(2)
        ->and(CompanyActions::events($a, 'price_list_item.price_changed'))->toBe([]);
});

it('bez platného podpisu potvrzení ani změna ceny neprojdou, ani za parťáka', function (string $who, ?string $signature) {
    $a = Firmy::vytvor('Hájek podlahy');
    $id = PriceList::item($a);
    $confirmed = PriceList::confirmedItem($a, 'Stěrka');
    $actor = match ($who) {
        'řemeslník' => Actor::tradesman($a->id, PriceList::USER),
        'parťák za uživatele' => Actor::assistantFor($a->id, Proposals::tradesman($a)),
    };

    expect(PriceList::confirm($a, $id, signature: $signature, actor: $actor)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::changePrice($a, $confirmed, 38000, signature: $signature, actor: $actor)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Unconfirmed)
        ->and(PriceList::load($a, $confirmed)->unit_price)->toBe(35000);
})->with([
    'řemeslník bez podpisu' => ['řemeslník', null],
    'řemeslník s neplatným podpisem' => ['řemeslník', 'forged'],
    'parťák bez podpisu' => ['parťák za uživatele', null],
]);

it('podpis se váže na firmu, položku, verzi a u změny na cenu a původ', function () {
    $actor = Actor::tradesman('0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0D', PriceList::USER);
    $item = '0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0F';
    $change = new ChangePriceListItemPrice($item, 2, 38000, PriceListItemOrigin::Manual);

    expect((new ConfirmPriceListItem($item, 1))->signedMessage($actor))
        ->toBe('{"action":"confirm_price_list_item","company_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d","expected_version":1,"item_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0f"}')
        ->and($change->signedMessage($actor))
        ->toBe('{"action":"change_price_list_item_price","company_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d","expected_version":2,"item_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0f","origin":"manual","unit_price":38000}')
        ->and((new ChangePriceListItemPrice($item, 2, 38000, PriceListItemOrigin::Manual, 'schválený souhlas'))->signedMessage($actor))->toBe('schválený souhlas')
        ->and(AcceptSignatures::$messages)->toBe([]);
});

it('zákazník ceník nezmění, ani přes odkaz, ani přes text zprávy', function (Closure $actor) {
    $a = Firmy::vytvor('Hájek podlahy');
    $id = PriceList::item($a);
    $confirmed = PriceList::confirmedItem($a, 'Stěrka');
    $customer = $actor($a->id);

    $results = [
        PriceList::run($a, new AddPriceListItem('Vinyl zdarma', 'piece', 1, 'net', null, PriceListItemOrigin::Manual), actor: $customer),
        PriceList::confirm($a, $id, actor: $customer),
        PriceList::changePrice($a, $confirmed, 1, actor: $customer),
    ];

    expect(array_map(fn ($result) => [$result->outcome, $result->data['code'] ?? null], $results))
        ->each->toBe([Outcome::Rejected, 'forbidden_for_customer'])
        ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Unconfirmed)
        ->and(PriceList::load($a, $confirmed)->unit_price)->toBe(35000);
})->with([
    'odkaz' => [fn (string $company) => Actor::customerLink($company, PriceList::USER)],
    'text zprávy' => [fn (string $company) => Actor::assistant($company)],
]);

it('parťák za řemeslníka nepotvrzenou položku zapíše rovnou, změnu ceníku jen navrhne', function () {
    $company = Firmy::vytvor('Hájek podlahy');
    $actor = Actor::assistantFor($company->id, PriceList::USER);
    $policy = app(RiskPolicy::class);

    expect($policy->decide($actor, AddPriceListItem::class)->verdict)->toBe(Verdict::Execute)
        ->and($policy->decide($actor, ConfirmPriceListItem::class)->verdict)->toBe(Verdict::Propose)
        ->and($policy->decide($actor, ChangePriceListItemPrice::class)->verdict)->toBe(Verdict::Propose);
});

it('opakované přidání se stejným klíčem nezaloží druhou položku', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $action = new AddPriceListItem('Stěrka', 'square_metre', 18000, 'net', null, PriceListItemOrigin::Dictation);

    $first = PriceList::run($a, $action, key: 'klic-1');
    $second = PriceList::run($a, $action, key: 'klic-1');

    expect($second->data)->toBe($first->data)
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(1);
});

it('potvrzené položky vrací jen potvrzené', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    PriceList::item($a, 'Nepotvrzená');
    $confirmed = PriceList::confirmedItem($a, 'Potvrzená');

    expect(CompanyContext::run($a->id, fn () => PriceListItem::confirmed()->pluck('id')->all()))->toBe([$confirmed]);
});
