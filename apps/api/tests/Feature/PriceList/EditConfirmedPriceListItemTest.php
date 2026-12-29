<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\PriceList\Actions\EditConfirmedPriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Úprava potvrzené položky ceníku (#525) přes šev akcí: název, jednotka nebo sazba s podpisem zařízení jako změna ceny
 * (zakladatel 8. 12. 2026: „Ano, operace úpravy“). Položka zůstává potvrzená; změna jednotky chce cenu v nové jednotce,
 * ať se položka tiše nepřecení. Odeslané nabídky a vystavené doklady drží svůj snímek. Podpis je falešný, skutečný klíč
 * ověřuje `PriceListDeviceSignatureTest`.
 */

beforeEach(fn () => PriceList::acceptSignatures());

it('upraví název i jednotku s cenou v nové jednotce; položka zůstane potvrzená', function () {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a, 'Kotvení lišt', 4000);

    $result = PriceList::edit($a, $id, 'Kotvení lišt na kus', 'piece', price: 1500);

    expect($result->ok())->toBeTrue()
        ->and($result->data)->toEqual(['item_id' => $id, 'version' => 3, 'outcome' => EditConfirmedPriceListItem::EDITED])
        ->and(PriceList::load($a, $id))
        ->name->toBe('Kotvení lišt na kus')
        ->unit->toBe(Unit::Piece)
        ->unit_price->toBe(1500)
        ->state->toBe(PriceListItemState::Confirmed)
        ->and(CompanyActions::events($a, 'price_list_item.edited'))->toEqual([[
            'type' => 'price_list_item.edited',
            'aggregate_id' => $id,
            'payload' => [
                'renamed' => true,
                'unit' => 'piece',
                'previous_unit' => 'square_metre',
                'unit_price' => 1500,
                'previous_unit_price' => 4000,
                'vat_code' => null,
                'previous_vat_code' => null,
            ],
        ]]);
});

it('plátci upraví jen sazbu, cena zůstane', function () {
    [$a, $id] = PriceList::payerItem();
    PriceList::confirm($a, $id);

    expect(PriceList::edit($a, $id, vatCode: 'reduced')->ok())->toBeTrue()
        ->and(PriceList::load($a, $id))->vat_code->toBe('reduced')->unit_price->toBe(35000)->state->toBe(PriceListItemState::Confirmed);
});

it('změna jednotky bez ceny ani cena bez změny jednotky neprojde a nic se nezmění', function (array $input, string $code) {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    expect(PriceList::edit($a, $id, ...$input))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => $code])
        ->and(PriceList::load($a, $id))->unit->toBe(Unit::SquareMetre)->unit_price->toBe(35000)->version->toBe(2);
})->with([
    'jednotka bez ceny' => [['unit' => 'metre'], 'unit_price_required'],
    'cena bez jednotky' => [['price' => 38000], 'unit_price_not_allowed'],
    'stejná cena bez jednotky' => [['price' => 35000], 'unit_price_not_allowed'],
]);

it('stejná podoba není změna: bez události a bez posunu verze', function () {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a);

    expect(PriceList::edit($a, $id, ' Pokládka vinylu ')->data)->toEqual(['item_id' => $id, 'version' => 2, 'outcome' => EditConfirmedPriceListItem::UNCHANGED])
        ->and(PriceList::load($a, $id)->version)->toBe(2)
        ->and(CompanyActions::events($a, 'price_list_item.edited'))->toBe([]);
});

it('nepotvrzenou položku odkáže na opravu, vyřazenou odmítne', function () {
    $a = Companies::create('Hájek podlahy');
    $unconfirmed = PriceList::item($a, 'Stěrka');
    $retired = PriceList::confirmedItem($a);
    PriceList::retire($a, $retired);

    expect(PriceList::edit($a, $unconfirmed, 'Stěrka nová', version: 1)->data['code'])->toBe('item_unconfirmed')
        ->and(PriceList::edit($a, $retired, 'Vinyl', version: 3)->data['code'])->toBe('item_retired')
        ->and(PriceList::load($a, $unconfirmed)->name)->toBe('Stěrka');
});

it('kontroly jako u přidání: název, sazba podle plátcovství, unikát mezi nevyřazenými', function (array $input, string $code) {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a);
    PriceList::item($a, 'Stěrka');

    expect(PriceList::edit($a, $id, ...$input)->data['code'])->toBe($code)
        ->and(PriceList::load($a, $id))->name->toBe('Pokládka vinylu')->version->toBe(2);
})->with([
    'prázdný název' => [['name' => ' '], 'invalid_name'],
    'jednotka mimo seznam' => [['unit' => 'kýbl', 'price' => 100], 'unit_not_listed'],
    'sazba u neplátce' => [['vatCode' => 'standard'], 'vat_code_not_applicable'],
    'jako jiná položka' => [['name' => 'Stěrka'], 'price_list_item_exists'],
]);

it('bez platného podpisu neprojde ani za parťáka, parťák úpravu jen navrhne; zastaralá verze je konflikt', function () {
    $a = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($a);
    $member = PriceList::member($a);
    $assistant = Actor::assistantFor($a->id, $member);

    expect(PriceList::edit($a, $id, 'Vinyl', signature: null)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::edit($a, $id, 'Vinyl', signature: 'forged')->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::edit($a, $id, 'Vinyl', signature: null, actor: $assistant)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(app(RiskPolicy::class)->decideFor($assistant, EditConfirmedPriceListItem::class, [])->verdict)->toBe(Verdict::Propose)
        ->and(PriceList::edit($a, $id, 'Vinyl', version: 1)->outcome)->toBe(Outcome::Conflict)
        ->and(PriceList::load($a, $id)->name)->toBe('Pokládka vinylu');
});

it('uživatel mimo firmu ani zákazník položku neupraví', function () {
    [$a, $b] = Companies::two();
    $id = PriceList::confirmedItem($a);

    expect(PriceList::edit($a, $id, 'Vinyl', actor: Actor::tradesman($a->id, PriceList::member($b)))->data['code'])->toBe('not_a_member')
        ->and(PriceList::edit($a, $id, 'Vinyl', actor: Actor::customerLink($a->id, '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e'))->data['code'])->toBe('forbidden_for_customer')
        ->and(PriceList::edit($a, $id, 'Vinyl', actor: Actor::assistant($a->id))->data['code'])->toBe('forbidden_for_customer')
        ->and(PriceList::load($a, $id)->name)->toBe('Pokládka vinylu');
});

it('podpis se váže na firmu, položku, verzi a celou novou podobu', function () {
    $actor = Actor::tradesman('0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0D', '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e');

    expect(EditConfirmedPriceListItem::direct('0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0F', 2, 'Vinyl', 'piece', 'standard', 1500)->signedMessage($actor))
        ->toBe('{"action":"edit_confirmed_price_list_item","company_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d","expected_version":2,"item_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0f","name":"Vinyl","unit":"piece","unit_price":1500,"vat_code":"standard"}')
        ->and(AcceptSignatures::$messages)->toBe([]);
});

/** Řádky nabídek a dokladů firmy se snímkem položky ceníku: název, jednotka, cena a sazba. */
function editedItemSnapshots(Company $company): array
{
    return CompanyContext::run($company->id, fn () => [
        'quote_lines' => DB::table('quote_lines')->orderBy('id')->get(['name', 'unit', 'unit_price', 'vat_code', 'price_list_item_id'])->map(fn ($row) => (array) $row)->all(),
        'document_lines' => DB::table('document_lines')->orderBy('id')->get(['name', 'unit', 'unit_price', 'vat_code', 'price_list_item_id'])->map(fn ($row) => (array) $row)->all(),
    ]);
}

it('odeslaná nabídka, vystavená faktura i koncept drží svůj snímek položky', function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $id = PriceList::confirmedItem($company);
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '+420601123456'));
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, QuoteLine::FROM_PRICE_LIST, $id)], 'net', '2026-11-05');
    $quote = CompanyActions::run($company, new CreateQuote($job, $content))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue()
        ->and(Issuing::issue($company, [Issuing::listedRow($id)])->ok())->toBeTrue();
    Issuing::draft($company, [Issuing::listedRow($id)]);
    $before = editedItemSnapshots($company);

    expect(PriceList::edit($company, $id, 'Vinyl na kus', 'piece', price: 9000)->ok())->toBeTrue()
        ->and(editedItemSnapshots($company))->toBe($before)
        ->and($before['quote_lines'])->toHaveCount(1)
        ->and($before['document_lines'])->toHaveCount(2);
});
