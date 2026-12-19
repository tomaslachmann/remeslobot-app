<?php

use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\PriceList;
use Tests\Support\Users\SignIns;

/*
 * Šev 1 (#1547): detail zakázky nese náklady a „zbývá na práci“ (`work_balance`), které počítá jediná definice
 * `JobWorkBalance` (#1467); API je jen ukáže v haléřích CZK. Neplátce DPH: základ celkem. Přehled vidí jen vlastník.
 *
 * | Situace | `work_balance` |
 * |---|---|
 * | faktura 15 130 Kč, náklad 2 000 Kč z věty | vyfakturováno 1 513 000, náklady 200 000, zbývá 1 313 000, kompletní |
 * | bez faktury, náklad 2 000 Kč | zbývá -200 000, `nothing_invoiced` |
 * | náklad s nejasnou měnou a náklad v EUR | neúplné (`unclear_costs`), EUR zvlášť |
 * | plátce DPH: faktura bez DPH 7 000 Kč, náklad z věty 1 000 Kč, náklad s nejasnou měnou 500 Kč (do rozdílu nejde) | `without_vat`, zbývá 600 000 haléřů, mezera `unclear_costs` |
 * | člen firmy čte detail | `null` |
 * | zakázka jiné firmy | 404 |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->job = DocumentDrafts::job($this->firm);
    $this->invoice = function (): void {
        $id = DocumentDrafts::create($this->firm, job: $this->job);
        GoldenDocuments::billedBuyer($this->firm, $id);
        GoldenDocuments::issue($this->firm, $id, CreditNotes::INVOICE);
    };
    $this->cost = function (?int $total, ?string $currency = 'CZK', array $unclear = []): void {
        $result = CompanyActions::run($this->firm, new RecordCost(
            CostOrigin::Spoken, null, $this->job, null, null, $total, $currency, null, $unclear, 'materiál',
        ), actor: Actor::tradesman($this->company, $this->user->id));
        expect($result->ok())->toBeTrue((string) $result->reason);
    };
    $this->detail = fn (?string $token = null, ?string $company = null, ?string $job = null) => $this->withToken($token ?? $this->token)
        ->getJson('/api/companies/'.($company ?? $this->company).'/drawer/records/jobs/'.($job ?? $this->job));
});

it('vyfakturováno minus náklady v haléřích, kompletní, shodně s kontraktem', function () {
    ($this->invoice)();
    ($this->cost)(200000);

    $read = ($this->detail)()->assertOk();

    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
    expect($read->json('work_balance'))->toBe([
        'basis' => 'with_vat',
        'currency' => 'CZK',
        'invoiced_hellers' => 1513000,
        'costs_hellers' => 200000,
        'remaining_hellers' => 1313000,
        'nothing_invoiced' => false,
        'complete' => true,
        'gaps' => [],
        'other_currencies' => [],
    ]);
});

it('bez faktury je rozdíl záporné náklady a nic nevyfakturováno', function () {
    ($this->cost)(200000);

    $balance = ($this->detail)()->assertOk()->json('work_balance');

    expect($balance['remaining_hellers'])->toBe(-200000)
        ->and($balance['invoiced_hellers'])->toBe(0)
        ->and($balance['nothing_invoiced'])->toBeTrue();
});

it('nejasná měna je neúplnost, náklad v EUR je zvlášť a do rozdílu nejde', function () {
    ($this->invoice)();
    ($this->cost)(200000);
    ($this->cost)(5000);
    // Nejasnou měnu zapíše jen účtenka z fotky; tady stačí stav, ve kterém náklad skončí (mimo hranice aplikace).
    DB::connection(Connections::OWNER)->table('costs')->where('total', 5000)->update(['currency' => null]);
    ($this->cost)(4000, 'EUR');

    $balance = ($this->detail)()->assertOk()->json('work_balance');

    expect($balance['complete'])->toBeFalse()
        ->and($balance['gaps'])->toBe([['kind' => 'unclear_costs', 'count' => 1]])
        ->and($balance['costs_hellers'])->toBe(200000)
        ->and($balance['other_currencies'])->toBe([['currency' => 'EUR', 'costs_hellers' => 4000, 'count' => 1]]);
});

it('plátce DPH: základ bez DPH a náklad s nejasnou měnou je mezera; mezera costs_without_vat_base má testy v #1467 (potřebuje fotku účtenky)', function () {
    PriceList::vatPayer($this->firm, true);
    $id = DocumentDrafts::create($this->firm, job: $this->job);
    GoldenDocuments::billedBuyer($this->firm, $id);
    GoldenDocuments::issue($this->firm, $id, GoldenTotals::all()['payer-net']['input']);
    ($this->cost)(100000);
    ($this->cost)(50000);
    // Nejasnou měnu zapíše jen účtenka z fotky; tady stačí stav, ve kterém náklad skončí (mimo hranice aplikace).
    DB::connection(Connections::OWNER)->table('costs')->where('total', 50000)->update(['currency' => null]);

    $read = ($this->detail)()->assertOk();

    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
    expect($read->json('work_balance'))->toMatchArray([
        'basis' => 'without_vat', 'invoiced_hellers' => 700000, 'costs_hellers' => 100000, 'remaining_hellers' => 600000,
        'complete' => false, 'gaps' => [['kind' => 'unclear_costs', 'count' => 1]],
    ]);
});

it('člen firmy náklady nevidí: work_balance je null, ostatní detail je celý', function () {
    ($this->invoice)();
    ($this->cost)(200000);
    $memberToken = SignIns::newUser($this);
    Companies::addMember($this->firm, (new User)->forceFill(['id' => (string) app(AccessTokens::class)->userId($memberToken)]), 'member');

    $read = ($this->detail)($memberToken)->assertOk();

    expect($read->json('work_balance'))->toBeNull()
        ->and($read->json('address'))->toBe("jobs/{$this->job}");
});

it('zakázka jiné firmy je 404', function () {
    $other = CompanyDetailsApi::owner($this);

    ($this->detail)($other['token'], $other['company'])->assertNotFound();
});
