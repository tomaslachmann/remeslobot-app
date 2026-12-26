<?php

use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Http\Resources\Drawer\DrawerRecordRowResource;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\PriceList;

/*
 * Šev 1 (#1548): řádek nákladu ve výpisu `costs` nese v HTTP odpovědi pole `cost`, ze kterého mobil ukáže částku
 * a doklad bez dalšího čtení: částka v nejmenší jednotce měny, měna, doklad, nejasné údaje a adresa zakázky.
 *
 * | Situace | `cost` |
 * |---|---|
 * | náklad z věty 2 000 Kč k zakázce | `total_hellers` 200000, `CZK`, `receipt` false, zakázka |
 * | režie bez zakázky | `job` je `null` |
 * | náklad s fotkou účtenky / bez ní | `receipt_file_id` je id souboru / `null` |
 * | jiný druh (zakázky) | pole `cost` v řádku není |
 * | plátce DPH, náklad 2 420 Kč s DPH 420 Kč | `work_balance_hellers` 200000 (základ), součet řádků = `costs_hellers` zakázky |
 * | neplátce, tentýž náklad | `work_balance_hellers` 242000, součet řádků = `costs_hellers` zakázky |
 * | náklad v EUR, nejasná částka, režie | `work_balance_hellers` je `null` |
 * | uložená odpověď hledání z doby před #1548 (cost bez `work_balance`) | `work_balance_hellers` je `null`, bez pádu |
 * | firma B čte výpis | náklady firmy A tam nejsou |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->job = DocumentDrafts::job($this->firm);
    $this->cost = function (?string $job, int $total) {
        $result = CompanyActions::run($this->firm, new RecordCost(CostOrigin::Spoken, null, $job, null, null, $total, 'CZK', null, [], 'materiál'),
            actor: Actor::tradesman($this->company, $this->user->id));
        expect($result->ok())->toBeTrue((string) $result->reason);
    };
    $this->list = fn (array $query, ?string $token = null, ?string $company = null) => $this->withToken($token ?? $this->token)
        ->getJson('/api/companies/'.($company ?? $this->company).'/drawer/records?'.http_build_query($query));
    /** Součet částek, kterými řádky nákladů zakázky vstupují do „zbývá na práci“, a `costs_hellers` dlaždice téže zakázky. */
    $this->sums = fn () => [
        array_sum(array_map(fn (array $row) => $row['cost']['work_balance_hellers'] ?? 0, ($this->list)(['kind' => 'costs', 'filters' => ['job_id' => $this->job]])->assertOk()->json('items'))),
        $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$this->job}")->assertOk()->json('work_balance.costs_hellers'),
    ];
});

it('řádek nákladu nese částku v haléřích, měnu, doklad, nejasné údaje a zakázku, shodně s kontraktem', function () {
    ($this->cost)($this->job, 200000);

    $read = ($this->list)(['kind' => 'costs', 'filters' => ['job_id' => $this->job]])->assertOk();

    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records');
    expect($read->json('items.0.cost'))->toMatchArray(['total_hellers' => 200000, 'currency' => 'CZK', 'receipt' => false, 'unclear' => [], 'job' => "jobs/{$this->job}"])
        ->and($read->json('items.0.cost.cost_id'))->toBeString();
});

it('receipt_file_id je soubor účtenky, bez dokladu null', function () {
    ($this->cost)($this->job, 200000);
    expect(($this->list)(['kind' => 'costs'])->assertOk()->json('items.0.cost.receipt_file_id'))->toBeNull();

    $stored = app(Files::class)->storeIncoming(Actor::system($this->company), FileFixtures::stream(FileFixtures::png('uctenka')), 'company', $this->company, 'communication');
    DB::connection(Connections::OWNER)->table('costs')->where('total', 200000)->update(['file_id' => $stored]);

    $read = ($this->list)(['kind' => 'costs'])->assertOk();
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records');
    expect($read->json('items.0.cost'))->toMatchArray(['receipt' => true, 'receipt_file_id' => $stored]);
});

it('režie nemá zakázku', function () {
    ($this->cost)(null, 50000);

    expect(($this->list)(['kind' => 'costs'])->assertOk()->json('items.0.cost.job'))->toBeNull();
});

it('řádek jiného druhu pole cost nemá', function () {
    $read = ($this->list)(['kind' => 'jobs'])->assertOk();

    expect($read->json('items.0'))->not->toHaveKey('cost');
});

it('firma B náklady firmy A nevidí', function () {
    ($this->cost)($this->job, 200000);
    $other = CompanyDetailsApi::owner($this);

    expect(($this->list)(['kind' => 'costs'], $other['token'], $other['company'])->assertOk()->json('items'))->toBe([]);
});

it('plátce DPH: řádek nese základ bez DPH a součet řádků je „Náklady“ dlaždice', function () {
    PriceList::vatPayer($this->firm, true);
    ($this->cost)($this->job, 242000);
    ($this->cost)($this->job, 100000);
    DB::connection(Connections::OWNER)->table('costs')->where('total', 242000)->update(['vat_amount' => 42000]);

    $rows = ($this->list)(['kind' => 'costs', 'filters' => ['job_id' => $this->job]])->assertOk()->json('items');

    expect(array_map(fn (array $row) => $row['cost']['work_balance_hellers'], $rows))->toEqualCanonicalizing([200000, 100000])
        ->and(($this->sums)())->toBe([300000, 300000]);
});

it('neplátce DPH: řádek nese celkovou částku a součet řádků je „Náklady“ dlaždice', function () {
    ($this->cost)($this->job, 242000);
    DB::connection(Connections::OWNER)->table('costs')->where('total', 242000)->update(['vat_amount' => 42000]);

    expect(($this->sums)())->toBe([242000, 242000]);
});

it('náklad v jiné měně, s nejasnou částkou a režie do výpočtu nevstupují', function () {
    ($this->cost)($this->job, 5000);
    DB::connection(Connections::OWNER)->table('costs')->where('total', 5000)->update(['currency' => 'EUR']);
    ($this->cost)($this->job, 7000);
    DB::connection(Connections::OWNER)->table('costs')->where('total', 7000)->update(['total' => null]);
    ($this->cost)(null, 9000);

    $rows = ($this->list)(['kind' => 'costs'])->assertOk()->json('items');

    expect(array_map(fn (array $row) => $row['cost']['work_balance_hellers'], $rows))->each->toBeNull();
});

it('uložená odpověď hledání z doby před #1548 nemá work_balance a řádek se vykreslí s null', function () {
    $stored = ['address' => 'costs/1', 'kind' => 'costs', 'title' => 'materiál', 'subtitle' => null, 'date' => null,
        'cost' => ['cost_id' => 'c1', 'total' => 200000, 'currency' => 'CZK', 'receipt' => false, 'unclear' => [], 'job' => null]];

    $json = (new DrawerRecordRowResource($stored))->toArray(request());

    expect($json['cost'])->toMatchArray(['total_hellers' => 200000, 'work_balance_hellers' => null]);
});
