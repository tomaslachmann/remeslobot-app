<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\PriceList\Actions\CorrectPriceListItem;
use App\Domain\PriceList\Actions\RetirePriceListItem;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\AcceptPreviewedPrices;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Vyřazení a oprava položky ceníku (#525, story #524 UC-5) přes šev akcí. Vyřazení je stav, ne smazání: položka
 * zůstane, z ceníku zmizí a stejný název a jednotku jde přidat znovu. Potvrzenou položku řemeslník vyřadí s podpisem
 * zařízení, nepotvrzenou Bára opraví sama (zakladatel 25. 11. 2026). Podpis je falešný, skutečný klíč ověřuje
 * `PriceListDeviceSignatureTest`.
 */

beforeEach(fn () => PriceList::acceptSignatures());

describe('vyřazení', function () {
    it('potvrzenou položku s podpisem vyřadí: zůstane, z potvrzených zmizí, posune verzi', function () {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::confirmedItem($a);

        $result = PriceList::retire($a, $id);

        expect($result->ok())->toBeTrue()
            ->and($result->data)->toBe(['item_id' => $id, 'version' => 3])
            ->and(PriceList::load($a, $id))->state->toBe(PriceListItemState::Retired)->unit_price->toBe(35000)->version->toBe(3)
            ->and(CompanyContext::run($a->id, fn () => PriceListItem::confirmed()->count()))->toBe(0)
            ->and(CompanyActions::events($a, 'price_list_item.retired'))->toEqual([[
                'type' => 'price_list_item.retired',
                'aggregate_id' => $id,
                'payload' => ['previous_state' => 'confirmed'],
            ]]);
    });

    it('vyřadí i nepotvrzenou položku', function () {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::item($a);

        expect(PriceList::retire($a, $id, 1)->ok())->toBeTrue()
            ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Retired)
            ->and(CompanyActions::events($a, 'price_list_item.retired')[0]['payload'])->toBe(['previous_state' => 'unconfirmed']);
    });

    it('vyřazenou položku nejde vyřadit znovu, potvrdit, změnit cenu ani opravit', function () {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::confirmedItem($a);
        PriceList::retire($a, $id);

        $results = [
            PriceList::retire($a, $id, 3),
            PriceList::confirm($a, $id, 3),
            PriceList::changePrice($a, $id, 38000, 3),
            PriceList::correct($a, $id, price: 38000, version: 3),
        ];

        expect(array_map(fn ($result) => [$result->outcome, $result->data['code'] ?? null], $results))
            ->each->toBe([Outcome::Rejected, 'item_retired'])
            ->and(PriceList::load($a, $id))->state->toBe(PriceListItemState::Retired)->unit_price->toBe(35000)->version->toBe(3);
    });

    it('po vyřazení jde stejný název a jednotku přidat znovu jako novou položku', function () {
        $a = Companies::create('Hájek podlahy');
        $old = PriceList::confirmedItem($a);
        PriceList::retire($a, $old);

        $result = PriceList::add($a, price: 39000);

        expect($result->ok())->toBeTrue()
            ->and($result->data['item_id'])->not->toBe($old)
            ->and(PriceList::load($a, $result->data['item_id']))->state->toBe(PriceListItemState::Unconfirmed)->unit_price->toBe(39000)
            ->and(PriceList::load($a, $old))->state->toBe(PriceListItemState::Retired)->unit_price->toBe(35000);
    });

    it('blok počítaný s vyřazenou položkou je zastaralý, jako by v ceníku nebyla', function () {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::confirmedItem($a);
        PriceList::retire($a, $id);

        $result = PriceList::run($a, new AcceptPreviewedPrices([new PreviewedPrice($id, 35000)]));

        expect($result->outcome)->toBe(Outcome::Rejected)
            ->and($result->data)->toMatchArray(['code' => 'stale_price_list_item', 'item_id' => $id]);
    });

    it('bez platného podpisu neprojde, ani za parťáka; zastaralá verze je konflikt', function (string $who, ?string $signature) {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::confirmedItem($a);
        $member = PriceList::member($a);
        $actor = $who === 'parťák' ? Actor::assistantFor($a->id, $member) : Actor::tradesman($a->id, $member);

        expect(PriceList::retire($a, $id, signature: $signature, actor: $actor)->outcome)->toBe(Outcome::RejectedSignature)
            ->and(PriceList::retire($a, $id, 1)->outcome)->toBe(Outcome::Conflict)
            ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Confirmed);
    })->with([
        'řemeslník bez podpisu' => ['řemeslník', null],
        'řemeslník s neplatným podpisem' => ['řemeslník', 'forged'],
        'parťák bez podpisu' => ['parťák', null],
    ]);

    it('uživatel mimo firmu ani zákazník položku nevyřadí', function () {
        [$a, $b] = Companies::two();
        $id = PriceList::confirmedItem($a);

        expect(PriceList::retire($a, $id, actor: Actor::tradesman($a->id, PriceList::member($b)))->data['code'])->toBe('not_a_member')
            ->and(PriceList::retire($a, $id, actor: Actor::assistant($a->id))->data['code'])->toBe('forbidden_for_customer')
            ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Confirmed);
    });

    it('podpis se váže na firmu, položku a verzi', function () {
        $actor = Actor::tradesman('0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0D', '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e');

        expect(RetirePriceListItem::direct('0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0F', 2)->signedMessage($actor))
            ->toBe('{"action":"retire_price_list_item","company_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d","expected_version":2,"item_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0f"}')
            ->and(AcceptSignatures::$messages)->toBe([]);
    });
});

describe('oprava', function () {
    it('opraví název, jednotku, cenu i sazbu naráz; položka zůstane nepotvrzená', function () {
        [$a, $id] = PriceList::payerItem();

        $result = PriceList::correct($a, $id, ' Kotvení lišt ', 'piece', 4000, 'reduced');

        expect($result->ok())->toBeTrue()
            ->and($result->data)->toBe(['item_id' => $id, 'version' => 2])
            ->and(PriceList::load($a, $id))
            ->name->toBe('Kotvení lišt')
            ->unit->toBe(Unit::Piece)
            ->unit_price->toBe(4000)
            ->vat_code->toBe('reduced')
            ->state->toBe(PriceListItemState::Unconfirmed)
            ->version->toBe(2)
            ->and(CompanyActions::events($a, 'price_list_item.corrected'))->toEqual([[
                'type' => 'price_list_item.corrected',
                'aggregate_id' => $id,
                'payload' => [
                    'renamed' => true,
                    'unit' => 'piece',
                    'previous_unit' => 'square_metre',
                    'unit_price' => 4000,
                    'previous_unit_price' => 35000,
                    'vat_code' => 'reduced',
                    'previous_vat_code' => 'standard',
                ],
            ]]);
    });

    it('položku, kterou po změně plátcovství nešlo potvrdit, jde opravit a potvrdit', function () {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::item($a);
        PriceList::vatPayer($a, true);

        expect(PriceList::confirm($a, $id)->data['code'])->toBe('vat_code_required')
            ->and(PriceList::correct($a, $id, vatCode: 'standard')->ok())->toBeTrue()
            ->and(PriceList::confirm($a, $id, 2)->ok())->toBeTrue()
            ->and(PriceList::load($a, $id))->state->toBe(PriceListItemState::Confirmed)->vat_code->toBe('standard');
    });

    it('potvrzenou položku neopraví: tu upraví úprava s podpisem', function () {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::confirmedItem($a);

        expect(PriceList::correct($a, $id, unit: 'piece', version: 2))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'already_confirmed'])
            ->and(PriceList::load($a, $id))->unit->toBe(Unit::SquareMetre)->version->toBe(2);
    });

    it('neplatný vstup, stejné hodnoty ani kolize položku nezmění', function (array $input, string $code) {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::item($a);
        PriceList::item($a, 'Stěrka');

        expect(PriceList::correct($a, $id, ...$input))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => $code])
            ->and(PriceList::load($a, $id))->name->toBe('Pokládka vinylu')->version->toBe(1)
            ->and(CompanyActions::events($a, 'price_list_item.corrected'))->toBe([]);
    })->with([
        'prázdný název' => [['name' => '  '], 'invalid_name'],
        'jednotka mimo seznam' => [['unit' => 'kýbl'], 'unit_not_listed'],
        'záporná cena' => [['price' => -1], 'invalid_price'],
        'sazba u neplátce' => [['vatCode' => 'standard'], 'vat_code_not_applicable'],
        'beze změny' => [['name' => ' Pokládka vinylu '], 'correction_unchanged'],
        'jako jiná položka' => [['name' => 'Stěrka'], 'price_list_item_exists'],
    ]);

    it('na název a jednotku vyřazené položky opravit jde', function () {
        $a = Companies::create('Hájek podlahy');
        $retired = PriceList::item($a, 'Stěrka');
        PriceList::retire($a, $retired, 1);
        $id = PriceList::item($a);

        expect(PriceList::correct($a, $id, name: 'Stěrka')->ok())->toBeTrue()
            ->and(PriceList::load($a, $id)->name)->toBe('Stěrka');
    });

    it('zastaralá verze je konflikt, uživatel mimo firmu neprojde', function () {
        [$a, $b] = Companies::two();
        $id = PriceList::item($a);
        PriceList::correct($a, $id, price: 36000);

        expect(PriceList::correct($a, $id, price: 37000)->outcome)->toBe(Outcome::Conflict)
            ->and(PriceList::correct($a, $id, price: 37000, version: 2, actor: Actor::tradesman($a->id, PriceList::member($b)))->data['code'])->toBe('not_a_member')
            ->and(PriceList::load($a, $id)->unit_price)->toBe(36000);
    });

    it('zákazník položku neopraví, ani přes odkaz, ani přes text zprávy', function (Closure $actor) {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::item($a);

        expect(PriceList::correct($a, $id, price: 1, actor: $actor($a->id)))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'forbidden_for_customer'])
            ->and(PriceList::load($a, $id))->unit_price->toBe(35000)->version->toBe(1);
    })->with([
        'odkaz' => [fn (string $company) => Actor::customerLink($company, '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e')],
        'text zprávy' => [fn (string $company) => Actor::assistant($company)],
    ]);

    it('parťák za řemeslníka opraví rovnou, vyřazení jen navrhne', function () {
        $a = Companies::create('Hájek podlahy');
        $id = PriceList::item($a);
        $actor = Actor::assistantFor($a->id, PriceList::member($a));
        $policy = app(RiskPolicy::class);
        $decision = $policy->decideFor($actor, CorrectPriceListItem::class, []);

        $result = PriceList::correct($a, $id, price: 36000, actor: $actor->under(VerdictCeiling::gate($decision->verdict, null, $decision->granted)));

        expect($decision->verdict)->toBe(Verdict::Execute)
            ->and($policy->decideFor($actor, RetirePriceListItem::class, [])->verdict)->toBe(Verdict::Propose)
            ->and($result->ok())->toBeTrue()
            ->and(PriceList::load($a, $id)->unit_price)->toBe(36000);
    });
});
