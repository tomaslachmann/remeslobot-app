<?php

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\PriceList;

/*
 * Šev 1 (#294): přihrádka Ceník pro aplikaci. Výpis jde přes registr druhů jako u ostatních
 * přihrádek, takže platí firma z požadavku. Nepotvrzená položka je odlišená stavem v řádku
 * (návrh 10c, 10d, 33: zákazníkovi z ní parťák nic neřekne); položky se mění hlasem, ne tady,
 * proto jen čtení. Vyřazená položka (#525) je vidět jen s filtrem `retired` a čtením podle adresy.
 */

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    PriceList::acceptSignatures();
});

/** Výpis položek ceníku přihlášeného řemeslníka. */
function priceListRecords(mixed $test, array $filters = [], ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/records?'.http_build_query(['kind' => 'price_list', ...($filters === [] ? [] : ['filters' => $filters])]));
}

/** Potvrzená vinylová podlaha den po lištách, ať je pořadí od nejnovější jednoznačné. */
function priceListItems(mixed $test): array
{
    $strips = PriceList::confirmedItem($test->firm, 'Lišty', 12000);
    $test->travel(1)->days();
    $vinyl = PriceList::item($test->firm, 'Pokládka vinylu', 35000);

    return ['strips' => $strips, 'vinyl' => $vinyl];
}

it('výpis řekne název, cenu v jednotce položky a stav; nepotvrzená položka je odlišená stavem', function () {
    $items = priceListItems($this);

    $response = priceListRecords($this)->assertOk();

    expect($response->json('count'))->toBe(2)
        ->and($response->json('items.*.address'))->toBe(["price_list/{$items['vinyl']}", "price_list/{$items['strips']}"])
        ->and($response->json('items.0'))->toMatchArray(['kind' => 'price_list', 'title' => 'Pokládka vinylu', 'subtitle' => '350 Kč/m²', 'status' => 'unconfirmed'])
        ->and($response->json('items.1'))->toMatchArray(['title' => 'Lišty', 'subtitle' => '120 Kč/m²', 'status' => 'confirmed']);
    ApiContract::matches($response, 'GET', '/companies/{company}/drawer/records');
});

it('filtr state vypíše jen potvrzené, nebo jen nepotvrzené; hodnota mimo výčet je odmítnutá', function () {
    $items = priceListItems($this);

    expect(priceListRecords($this, ['state' => 'confirmed'])->assertOk()->json('items.*.address'))->toBe(["price_list/{$items['strips']}"])
        ->and(priceListRecords($this, ['state' => 'unconfirmed'])->assertOk()->json('items.*.address'))->toBe(["price_list/{$items['vinyl']}"]);
    expect(priceListRecords($this, ['state' => 'done'])->assertUnprocessable()->json('code'))->toBe('invalid_record_filter');
});

it('hledá se v názvu a celá položka nese cenu v haléřích, sazbu a původ', function () {
    $items = priceListItems($this);

    $found = CompanyContext::run($this->company, function () use ($items) {
        $kinds = app(RecordKinds::class);
        $actor = Actor::tradesman($this->company, PriceList::member($this->firm));

        return [
            'rows' => $kinds->search(new TextQuery('vinyl'), $kinds->query('price_list'), $actor)->items,
            'item' => $kinds->read("price_list/{$items['vinyl']}", $actor),
        ];
    });

    expect(array_map(fn ($row) => $row->title, $found['rows']))->toBe(['Pokládka vinylu'])
        ->and($found['item'])->toBe([
            'address' => "price_list/{$items['vinyl']}",
            'name' => 'Pokládka vinylu',
            'unit' => 'square_metre',
            'unit_price_hellers' => 35000,
            'currency' => 'CZK',
            'vat_code' => null,
            'state' => 'unconfirmed',
            'origin' => 'dictation',
            'quotes_count' => 0,
        ]);
});

it('dlaždice Ceníku nese počet všech položek, potvrzených i čekajících', function () {
    $entry = fn (): TestResponse => $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk();
    $count = fn (TestResponse $response): ?int => collect($response->json('sections'))->firstWhere('name', 'price_list')['count'] ?? null;

    $empty = $entry();
    priceListItems($this);
    $filled = $entry();

    expect($count($empty))->toBe(0)->and($count($filled))->toBe(2);
    ApiContract::matches($filled, 'GET', '/companies/{company}/drawer');
});

it('vyřazenou položku výpis, hledání ani dlaždice nevrací; vrátí ji filtr retired a čtení podle adresy se stavem', function () {
    $items = priceListItems($this);
    $retired = PriceList::confirmedItem($this->firm, 'Pokládka koberce', 20000);
    PriceList::retire($this->firm, $retired);
    $tile = collect($this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk()->json('sections'))->firstWhere('name', 'price_list');

    $found = CompanyContext::run($this->company, function () use ($retired) {
        $kinds = app(RecordKinds::class);
        $actor = Actor::tradesman($this->company, PriceList::member($this->firm));

        return [
            'rows' => $kinds->search(new TextQuery('pokládka'), $kinds->query('price_list'), $actor)->items,
            'item' => $kinds->read("price_list/{$retired}", $actor),
        ];
    });

    expect(priceListRecords($this)->assertOk()->json('items.*.address'))->toBe(["price_list/{$items['vinyl']}", "price_list/{$items['strips']}"])
        ->and($tile['count'] ?? null)->toBe(2)
        ->and(array_map(fn ($row) => $row->title, $found['rows']))->toBe(['Pokládka vinylu'])
        ->and(priceListRecords($this, ['state' => 'retired'])->assertOk()->json('items'))->toHaveCount(1)
        ->and(priceListRecords($this, ['state' => 'retired'])->json('items.0'))->toMatchArray(['address' => "price_list/{$retired}", 'status' => 'retired'])
        ->and($found['item'])->toMatchArray(['address' => "price_list/{$retired}", 'name' => 'Pokládka koberce', 'state' => 'retired']);
});

it('firma A nedostane ceník firmy B: ani výpisem, ani přes ID firmy B, ani v počtu na dlaždici', function () {
    $mine = PriceList::item($this->firm, 'Pokládka vinylu');
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);
    $theirs = PriceList::item(Companies::find($foreign), 'Cizí položka');

    expect(priceListRecords($this)->assertOk()->json('items.*.address'))->toBe(["price_list/{$mine}"])
        ->and(priceListRecords($this, token: $foreignToken, company: $foreign)->assertOk()->json('items.*.address'))->toBe(["price_list/{$theirs}"]);
    priceListRecords($this, company: $foreign)->assertNotFound();
});
