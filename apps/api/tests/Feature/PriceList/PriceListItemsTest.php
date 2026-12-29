<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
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
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Ceník (#25) přes šev akcí: položka je nepotvrzená, dokud ji řemeslník nepotvrdí, změna ceny je
 * nová hodnota s původem a stará zůstává v logu. Potvrzení a změna ceny jsou změna ceníku: bez
 * podpisu zařízení neprojdou. Podpis je tady falešný, skutečný klíč ověřuje
 * `PriceListDeviceSignatureTest`. Kdo smí: kdokoli ve firmě (zakladatel k #25), uživatel mimo firmu ne.
 */

beforeEach(fn () => PriceList::acceptSignatures());

function setVatPayer(Company $company, bool $payer): void
{
    PriceList::run($company, new RunStatement('update companies set vat_payer = ? where id = ?', [$payer ? 'true' : 'false', $company->id]));
}

it('položka přidaná z diktátu je nepotvrzená, má všechna pole a událost bez názvu', function () {
    $a = Companies::create('Hájek podlahy');

    $result = PriceList::add($a, '  Pokládka vinylu ', 'square_metre', 35000);
    $item = PriceList::load($a, $result->data['item_id']);

    expect($result->ok())->toBeTrue()
        ->and($result->data['version'])->toBe(1)
        ->and($item)
        ->name->toBe('Pokládka vinylu')
        ->unit->toBe(Unit::SquareMetre)
        ->unit_price->toBe(35000)
        ->currency->toBe('CZK')
        ->vat_code->toBeNull()
        ->state->toBe(PriceListItemState::Unconfirmed)
        ->origin->toBe(PriceListItemOrigin::Dictation)
        ->version->toBe(1)
        ->and(CompanyActions::events($a, 'price_list_item.'))->toEqual([[
            'type' => 'price_list_item.added',
            'aggregate_id' => $item->id,
            'payload' => ['unit' => 'square_metre', 'unit_price' => 35000, 'vat_code' => null, 'origin' => 'dictation'],
        ]]);
});

it('položka z rozhovoru má původ conversation a je taky nepotvrzená', function () {
    $a = Companies::create('Hájek podlahy');

    $item = PriceList::load($a, PriceList::add($a, origin: PriceListItemOrigin::Conversation)->data['item_id']);

    expect($item)->origin->toBe(PriceListItemOrigin::Conversation)->state->toBe(PriceListItemState::Unconfirmed);
});

it('jednotka mimo seznam nevznikne a řemeslník dostane seznam k upřesnění', function (string $unit) {
    $a = Companies::create('Hájek podlahy');

    $result = PriceList::add($a, unit: $unit);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'unit_not_listed', 'units' => Unit::values()])
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(0);
})->with(['bm', 'kýbl', 'm²', '']);

it('neplatný vstup položku nezaloží', function (string $code, array $input) {
    $a = Companies::create('Hájek podlahy');

    $result = PriceList::add($a, ...$input);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code)
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(0);
})->with([
    'prázdný název' => ['invalid_name', ['name' => '   ']],
    'název bez písmene a číslice' => ['invalid_name', ['name' => '— . !']],
    'dlouhý název' => ['invalid_name', ['name' => str_repeat('š', 201)]],
    'záporná cena' => ['invalid_price', ['price' => -1]],
    'cena nad 2^53 − 1' => ['invalid_price', ['price' => PriceListItem::MAX_PRICE + 1]],
    'neplátce se sazbou' => ['vat_code_not_applicable', ['vatCode' => 'standard']],
]);

it('projde cena nula, nejvyšší cena, nejdelší název i název ze samých číslic', function (array $input) {
    $a = Companies::create('Hájek podlahy');

    expect(PriceList::add($a, ...$input)->ok())->toBeTrue();
})->with([
    'nula' => [['price' => 0]],
    'nejvyšší cena' => [['price' => PriceListItem::MAX_PRICE]],
    'nejdelší název' => [['name' => str_repeat('š', 200)]],
    'číslice' => [['name' => '42']],
]);

it('plátce potřebuje platnou sazbu', function (?string $vatCode, ?string $code) {
    $a = Companies::create('Hájek podlahy');
    setVatPayer($a, true);

    $result = PriceList::add($a, vatCode: $vatCode);

    expect($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe($code === null ? 1 : 0);
})->with([
    'bez sazby' => [null, 'vat_code_required'],
    'neznámá sazba' => ['super', 'vat_rate_not_found'],
    'sazba platná dnes' => ['reduced', null],
]);

it('stejný název a jednotku ve firmě nejde přidat znovu, bez ohledu na stav', function (bool $confirmed) {
    $a = Companies::create('Hájek podlahy');
    $id = $confirmed ? PriceList::confirmedItem($a) : PriceList::item($a);

    $result = PriceList::add($a, ' Pokládka vinylu ', price: 40000);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'price_list_item_exists', 'item_id' => $id])
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(1)
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);
})->with(['nepotvrzená' => [false], 'potvrzená' => [true]]);

it('jiná jednotka nebo jinak napsaný název je jiná položka, jiná firma taky', function () {
    [$a, $b] = Companies::two();
    PriceList::item($a);

    expect(PriceList::add($a, unit: 'piece')->ok())->toBeTrue()
        ->and(PriceList::add($a, 'pokládka vinylu')->ok())->toBeTrue()
        ->and(PriceList::add($b)->ok())->toBeTrue();
});

it('potvrzení s podpisem položku potvrdí, posune verzi a nechá cenu i původ', function () {
    $a = Companies::create('Hájek podlahy');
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
            'payload' => ['unit_price' => 35000, 'vat_code' => null],
        ]]);
});

it('potvrzenou položku nejde potvrdit znovu a zastaralé potvrzení je konflikt', function () {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    expect(PriceList::confirm($a, $id, 2))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'already_confirmed'])
        ->and(PriceList::confirm($a, $id, 1)->outcome)->toBe(Outcome::Conflict)
        ->and(PriceList::load($a, $id)->version)->toBe(2);
});

it('po změně plátcovství nevznikne potvrzená položka v rozporu se sazbou', function (bool $payerAtAdd, ?string $vatCode, string $code) {
    $a = Companies::create('Hájek podlahy');
    setVatPayer($a, $payerAtAdd);
    $id = PriceList::add($a, vatCode: $vatCode)->data['item_id'];
    setVatPayer($a, ! $payerAtAdd);

    $result = PriceList::confirm($a, $id);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code)
        ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Unconfirmed);
})->with([
    'stal se plátcem, položka bez sazby' => [false, null, 'vat_code_required'],
    'přestal být plátcem, položka se sazbou' => [true, 'standard', 'vat_code_not_applicable'],
]);

it('původ patří k ceně: oprava nepotvrzené položky z fotky ho přepíše jen s novou cenou nebo jednotkou a potvrzení ho nechá (#63)', function (array $input, PriceListItemOrigin $origin) {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::add($a, origin: PriceListItemOrigin::Photo)->data['item_id'];

    expect(PriceList::correct($a, $id, ...$input)->ok())->toBeTrue()
        ->and(PriceList::confirm($a, $id, 2)->ok())->toBeTrue()
        ->and(PriceList::load($a, $id))->origin->toBe($origin)->state->toBe(PriceListItemState::Confirmed);
})->with([
    'nová cena' => [['price' => 9900], PriceListItemOrigin::Conversation],
    'nová jednotka' => [['unit' => 'piece'], PriceListItemOrigin::Conversation],
    'jen nový název' => [['name' => 'Pokládka lina'], PriceListItemOrigin::Photo],
]);

it('původ patří k ceně: úprava potvrzené položky z fotky ho přepíše jen se změnou jednotky a ceny (#63)', function (array $input, PriceListItemOrigin $origin) {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::add($a, origin: PriceListItemOrigin::Photo)->data['item_id'];
    PriceList::confirm($a, $id);

    expect(PriceList::edit($a, $id, ...$input)->ok())->toBeTrue()
        ->and(PriceList::load($a, $id))->origin->toBe($origin);
})->with([
    'jednotka a cena' => [['unit' => 'piece', 'price' => 9000], PriceListItemOrigin::Conversation],
    'jen nový název' => [['name' => 'Pokládka lina'], PriceListItemOrigin::Photo],
]);

it('změna ceny potvrzené položky je nová hodnota s původem a stará zůstává v logu', function () {
    $a = Companies::create('Hájek podlahy');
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

it('cenu jde změnit na nulu i na nejvyšší cenu', function (int $price) {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    expect(PriceList::changePrice($a, $id, $price)->ok())->toBeTrue()
        ->and(PriceList::load($a, $id)->unit_price)->toBe($price);
})->with([0, PriceListItem::MAX_PRICE]);

it('změna ceny nepotvrzené položky ji nepotvrdí', function () {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::item($a);

    expect(PriceList::changePrice($a, $id, 38000, 1)->ok())->toBeTrue()
        ->and(PriceList::load($a, $id))->unit_price->toBe(38000)->state->toBe(PriceListItemState::Unconfirmed);
});

it('změnu ceny odmítne stejná i neplatná cena, zastaralá verze je konflikt, nic se nezapíše', function () {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    expect(PriceList::changePrice($a, $id, 35000))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'price_unchanged'])
        ->and(PriceList::changePrice($a, $id, -1))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'invalid_price'])
        ->and(PriceList::changePrice($a, $id, PriceListItem::MAX_PRICE + 1))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'invalid_price'])
        ->and(PriceList::changePrice($a, $id, 38000, 1)->outcome)->toBe(Outcome::Conflict)
        ->and(PriceList::load($a, $id))->unit_price->toBe(35000)->version->toBe(2)
        ->and(CompanyActions::events($a, 'price_list_item.price_changed'))->toBe([]);
});

it('člen firmy položku potvrdí a změní cenu, role nerozhoduje', function (string $role) {
    $a = Companies::create('Hájek podlahy');
    $user = Companies::user();
    Companies::addMember($a, $user, $role);
    $actor = Actor::tradesman($a->id, $user->id);
    $id = PriceList::item($a);

    expect(PriceList::confirm($a, $id, actor: $actor)->ok())->toBeTrue()
        ->and(PriceList::changePrice($a, $id, 38000, actor: $actor)->ok())->toBeTrue()
        ->and(PriceList::load($a, $id))->state->toBe(PriceListItemState::Confirmed)->unit_price->toBe(38000);
})->with(['owner', 'member']);

it('uživatel mimo firmu neprojde, ani s platným podpisem', function () {
    [$a, $b] = Companies::two();
    $id = PriceList::confirmedItem($a, 'Stěrka');
    $unconfirmed = PriceList::item($a);
    $outsider = Actor::tradesman($a->id, PriceList::member($b));

    expect(PriceList::confirm($a, $unconfirmed, actor: $outsider))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'not_a_member'])
        ->and(PriceList::changePrice($a, $id, 38000, actor: $outsider))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'not_a_member'])
        ->and(PriceList::load($a, $unconfirmed)->state)->toBe(PriceListItemState::Unconfirmed)
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);
});

it('bez platného podpisu potvrzení ani změna ceny neprojdou, ani za parťáka', function (string $who, ?string $signature) {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::item($a);
    $confirmed = PriceList::confirmedItem($a, 'Stěrka');
    $member = PriceList::member($a);
    $actor = $who === 'parťák' ? Actor::assistantFor($a->id, $member) : Actor::tradesman($a->id, $member);

    expect(PriceList::confirm($a, $id, signature: $signature, actor: $actor)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::changePrice($a, $confirmed, 38000, signature: $signature, actor: $actor)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Unconfirmed)
        ->and(PriceList::load($a, $confirmed)->unit_price)->toBe(35000);
})->with([
    'řemeslník bez podpisu' => ['řemeslník', null],
    'řemeslník s neplatným podpisem' => ['řemeslník', 'forged'],
    'parťák bez podpisu' => ['parťák', null],
]);

it('podpis se váže na firmu, položku, verzi a u změny na cenu a původ', function () {
    $actor = Actor::tradesman('0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0D', '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e');
    $item = '0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0F';

    expect(ConfirmPriceListItem::direct($item, 1)->signedMessage($actor))
        ->toBe('{"action":"confirm_price_list_item","company_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d","expected_version":1,"item_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0f"}')
        ->and(ChangePriceListItemPrice::direct($item, 2, 38000, PriceListItemOrigin::Manual)->signedMessage($actor))
        ->toBe('{"action":"change_price_list_item_price","company_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d","expected_version":2,"item_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0f","origin":"manual","unit_price":38000}')
        ->and(AcceptSignatures::$messages)->toBe([]);
});

it('podepsanou zprávu nejde akci vnutit zvenku', function () {
    expect(fn () => new ChangePriceListItemPrice('0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0f', 2, 38000, PriceListItemOrigin::Manual, 'stará zpráva'))->toThrow(Error::class);
});

it('zákazník ceník nezmění, ani přes odkaz, ani přes text zprávy', function (Closure $actor) {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::item($a);
    $confirmed = PriceList::confirmedItem($a, 'Stěrka');
    $customer = $actor($a->id);

    $results = [
        PriceList::run($a, new AddPriceListItem('Vinyl zdarma', 'piece', 1, null, PriceListItemOrigin::Manual), actor: $customer),
        PriceList::confirm($a, $id, actor: $customer),
        PriceList::changePrice($a, $confirmed, 1, actor: $customer),
    ];

    expect(array_map(fn ($result) => [$result->outcome, $result->data['code'] ?? null], $results))
        ->each->toBe([Outcome::Rejected, 'forbidden_for_customer'])
        ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Unconfirmed)
        ->and(PriceList::load($a, $confirmed)->unit_price)->toBe(35000);
})->with([
    'odkaz' => [fn (string $company) => Actor::customerLink($company, '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e')],
    'text zprávy' => [fn (string $company) => Actor::assistant($company)],
]);

it('parťák za řemeslníka nepotvrzenou položku zapíše rovnou, změnu ceníku jen navrhne', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = Actor::assistantFor($company->id, PriceList::member($company));
    $policy = app(RiskPolicy::class);

    expect($policy->decideFor($actor, AddPriceListItem::class, [])->verdict)->toBe(Verdict::Execute)
        ->and($policy->decideFor($actor, ConfirmPriceListItem::class, [])->verdict)->toBe(Verdict::Propose)
        ->and($policy->decideFor($actor, ChangePriceListItemPrice::class, [])->verdict)->toBe(Verdict::Propose);
});

it('parťák pod stropem brány nepotvrzenou položku opravdu zapíše', function () {
    $company = Companies::create('Hájek podlahy');
    $actor = Actor::assistantFor($company->id, PriceList::member($company));
    $decision = app(RiskPolicy::class)->decideFor($actor, AddPriceListItem::class, []);

    $result = PriceList::run(
        $company,
        new AddPriceListItem('Vinyl', 'piece', 100, null, PriceListItemOrigin::Conversation),
        actor: $actor->under(VerdictCeiling::gate($decision->verdict, null, $decision->granted)),
    );

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(PriceList::load($company, $result->data['item_id'])->state)->toBe(PriceListItemState::Unconfirmed);
});

it('opakované přidání se stejným klíčem nezaloží druhou položku', function () {
    $a = Companies::create('Hájek podlahy');
    $action = new AddPriceListItem('Stěrka', 'square_metre', 18000, null, PriceListItemOrigin::Dictation);

    $first = PriceList::run($a, $action, key: 'klic-1');
    $second = PriceList::run($a, $action, key: 'klic-1');

    expect($second->data)->toBe($first->data)
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(1);
});

it('potvrzené položky vrací jen potvrzené', function () {
    $a = Companies::create('Hájek podlahy');
    PriceList::item($a, 'Nepotvrzená');
    $confirmed = PriceList::confirmedItem($a, 'Potvrzená');

    expect(CompanyContext::run($a->id, fn () => PriceListItem::confirmed()->pluck('id')->all()))->toBe([$confirmed]);
});
