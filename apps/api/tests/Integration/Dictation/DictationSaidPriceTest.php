<?php

use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\ItemDictations;
use Tests\Support\PriceList;

/*
 * Řečená cena u položky ceníku (#1162, návrh §3.4), šev 4: „vinyl za 380“ u položky za 350 Kč
 * kód nepřepočítá ani nenavrhne změnu ceníku, ale po domluvení se zeptá „Kterou cenu?“ se třemi
 * možnostmi. Jednorázová cena zůstane v bloku jako `origin: said` bez návrhu, „změnit ceník“ je
 * návrh ke schválení (`DictationProposalTest`). Porovnává se jen strukturovaná hodnota, model je fake.
 *
 * | Diktát / odpověď | Blok | Návrh |
 * |---|---|---|
 * | vinyl za 380, ceník 350 | cena nejasná, otázka se třemi možnostmi | žádný |
 * | „jednorázově“ | cena 380 `said`, zamčená | žádný, ceník 350 |
 * | „cena ceníku“ | cena 350 `price_list`, zamčená | žádný |
 * | „změnit ceník“ | cena 380 `price_list_change` | „Změň ceník“ (`DictationProposalTest`) |
 * | možnost, kterou otázka nenabídla | beze změny | 422 `answer_not_offered` |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($this->companyId);
    PriceList::acceptSignatures();
    $this->itemId = PriceList::confirmedItem($this->company);
});

/** @return TestResponse<Response> */
function vinylFor380(object $test): TestResponse
{
    return ItemDictations::finished($test, $test->token, $test->companyId, [['item' => ItemDictations::said($test->itemId, 'vinyl'), 'price' => ItemDictations::price(38000)]]);
}

/**
 * @param  TestResponse<Response>  $state
 * @return array<string, mixed>
 */
function saidPriceSlot(TestResponse $state): array
{
    return collect($state->json('slots'))->firstWhere('slot', 'rows[r1].price');
}

/** @return list<Proposal> */
function saidPriceProposals(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => Proposal::query()->get()->all());
}

it('řečená cena jiná než ceník skončí otázkou „Kterou cenu?“ se třemi možnostmi, ne návrhem', function () {
    $finished = vinylFor380($this);
    $price = ItemDictations::price(38000);

    expect($finished->json('questions'))->toEqual([[
        'slots' => ['rows[r1].price'],
        'question' => 'Pokládka vinylu: v ceníku 350 Kč za m², v diktátu 380 Kč. Kterou cenu?',
        'options' => [
            ['origin' => 'price_list', 'amount' => 35000] + $price,
            ['origin' => 'said'] + $price,
            ['origin' => 'price_list_change'] + $price,
        ],
        'correction' => null,
    ]])
        ->and(saidPriceSlot($finished))->toMatchArray(['state' => 'unclear', 'value' => $price])
        ->and($finished->json('proposal_ids'))->toBe([])
        ->and(saidPriceProposals($this->companyId))->toBe([]);
});

it('odpověď „jednorázově“ dá blok s řečenou cenou `said` bez návrhu změny ceníku', function () {
    $answered = ItemDictations::choose($this, $this->token, $this->companyId, vinylFor380($this), 1)->assertOk();

    expect(saidPriceSlot($answered))->toMatchArray(['state' => 'locked', 'value' => ['origin' => 'said'] + ItemDictations::price(38000)])
        ->and($answered->json('questions'))->toBe([])
        ->and($answered->json('proposal_ids'))->toBe([])
        ->and(saidPriceProposals($this->companyId))->toBe([])
        ->and(PriceList::load($this->company, $this->itemId)->unit_price)->toBe(35000);
});

it('odpověď „cena ceníku“ dá blok s cenou ceníku bez návrhu', function () {
    $answered = ItemDictations::choose($this, $this->token, $this->companyId, vinylFor380($this), 0)->assertOk();

    expect(saidPriceSlot($answered))->toMatchArray(['state' => 'locked', 'value' => ['origin' => 'price_list', 'amount' => 35000] + ItemDictations::price(38000)])
        ->and($answered->json('questions'))->toBe([])
        ->and($answered->json('proposal_ids'))->toBe([]);
});

it('volbu, kterou otázka nenabídla, odpověď neprojde a diktát zůstane, jak byl', function (array $forged) {
    $finished = vinylFor380($this);
    $question = $finished->json('questions.0');

    DictationApi::answer($this, $this->token, $this->companyId, (string) $finished->json('id'), $question, 'rows[r1].price', $forged)
        ->assertStatus(422)->assertJson(['code' => 'answer_not_offered']);
    expect(CompanyContext::run($this->companyId, fn () => DB::table('dictations')->value('questions')))->json()->toEqual([$question])
        ->and(saidPriceProposals($this->companyId))->toBe([]);
})->with([
    'změna ceníku na jinou částku' => [['origin' => 'price_list_change', 'amount' => 50000] + ItemDictations::price(38000)],
    'jednorázově jiná částka' => [['origin' => 'said', 'amount' => 1] + ItemDictations::price(38000)],
    'řečená cena bez volby' => [ItemDictations::price(38000)],
]);
