<?php

use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

/*
 * Šev 1 (#1548): řádek nákladu ve výpisu `costs` nese v HTTP odpovědi pole `cost`, ze kterého mobil ukáže částku
 * a doklad bez dalšího čtení: částka v nejmenší jednotce měny, měna, doklad, nejasné údaje a adresa zakázky.
 *
 * | Situace | `cost` |
 * |---|---|
 * | náklad z věty 2 000 Kč k zakázce | `total_hellers` 200000, `CZK`, `receipt` false, zakázka |
 * | režie bez zakázky | `job` je `null` |
 * | jiný druh (zakázky) | pole `cost` v řádku není |
 * | firma B čte výpis | náklady firmy A tam nejsou |
 */

uses(CleanDatabase::class);

beforeEach(function () {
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
});

it('řádek nákladu nese částku v haléřích, měnu, doklad, nejasné údaje a zakázku, shodně s kontraktem', function () {
    ($this->cost)($this->job, 200000);

    $read = ($this->list)(['kind' => 'costs', 'filters' => ['job_id' => $this->job]])->assertOk();

    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records');
    expect($read->json('items.0.cost'))->toMatchArray(['total_hellers' => 200000, 'currency' => 'CZK', 'receipt' => false, 'unclear' => [], 'job' => "jobs/{$this->job}"])
        ->and($read->json('items.0.cost.cost_id'))->toBeString();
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
