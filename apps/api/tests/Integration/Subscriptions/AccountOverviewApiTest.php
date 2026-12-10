<?php

use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Subscriptions\Overview\AccountOverview;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;

/*
 * Přehled účtu (#1630, story #82): jedna čtecí trasa pro obrazovku Účet. Čte z předplatného, útraty
 * modelu, stropů a stavu firmy; nic nezapisuje. Stropy útraty jsou z konfigurace (100 a 300 Kč),
 * kurz 20 Kč/USD.
 */

uses(CleanDatabase::class);

const ACCOUNT_PATH = '/companies/{company}/account';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    ['token' => $this->token, 'company' => $this->companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($this->companyId);
});

function accountOf(object $test): Illuminate\Testing\TestResponse
{
    return $test->withToken($test->token)->getJson("/api/companies/{$test->companyId}/account");
}

it('pilotní firma: tarif, minuty, strop doplatku, útrata proti stropům, stav, bez řádku platby', function () {
    $subscription = CompanyContext::run($this->companyId, fn () => Subscription::query()->sole());

    $response = accountOf($this)->assertOk();

    expect($response->json())->toBe([
        'plan' => $subscription->plan,
        'minutes' => [
            'used' => 0,
            'included' => $subscription->minutes_included,
            'month_start' => $subscription->minutes_month_start->toIso8601String(),
        ],
        'overage_cap' => $subscription->overage_cap,
        'model_spend' => ['spent' => 0, 'soft_cap' => 10_000, 'hard_cap' => 30_000, 'state' => 'below'],
        'mode' => 'trial',
        'mode_reason' => null,
        'payment' => null,
    ]);
    ApiContract::matches($response, 'GET', ACCOUNT_PATH);
});

it('útrata modelu za měsíc přes měkký strop: částka v haléřích a stav soft', function () {
    CompanySpends::spentToday($this->company, 150);

    expect(accountOf($this)->assertOk()->json('model_spend'))
        ->toBe(['spent' => 15_000, 'soft_cap' => 10_000, 'hard_cap' => 30_000, 'state' => 'soft']);
});

it('bez kurzu ČNB je útrata neznámá, nic se neodhaduje', function () {
    CompanySpends::spent($this->company, (string) $this->company->today(), 50 * CompanySpends::MICRO_USD_PER_CROWN_AT_20);

    expect(accountOf($this)->assertOk()->json('model_spend.spent'))->toBeNull();
});

it('firma v úsporném režimu z tvrdého stropu vrátí stav a důvod', function () {
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));

    $response = accountOf($this)->assertOk();

    expect($response->json('mode'))->toBe('reduced')
        ->and($response->json('mode_reason'))->toBe('hard_cap')
        ->and($response->json('model_spend.state'))->toBe('hard');
    ApiContract::matches($response, 'GET', ACCOUNT_PATH);
});

it('se zapnutými platbami: cenový bod bez DPH a s DPH, měna, období a konec zkušebního období', function () {
    config([AccountOverview::PAYMENTS_CONFIG => true]);
    DB::connection(Connections::OWNER)->table('subscriptions')->where('company_id', $this->companyId)->update(['price_point' => 49_900]);
    $subscription = CompanyContext::run($this->companyId, fn () => Subscription::query()->sole());

    $response = accountOf($this)->assertOk();

    expect($response->json('payment'))->toBe([
        'price_point' => 49_900,
        'price_point_with_vat' => 60_379,
        'currency' => 'CZK',
        'billing_period' => $subscription->billing_period,
        'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
    ]);
    ApiContract::matches($response, 'GET', ACCOUNT_PATH);
});

it('po zkušebním období řádek platby konec zkušebního období nemá', function () {
    config([AccountOverview::PAYMENTS_CONFIG => true]);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->companyId)->update(['mode' => 'active']);

    expect(accountOf($this)->assertOk()->json('payment.trial_ends_at'))->toBeNull();
});

it('čtení nic nezapisuje', function () {
    $before = CompanyActions::count($this->company, 'domain_events');

    accountOf($this)->assertOk();
    accountOf($this)->assertOk();

    expect(CompanyActions::count($this->company, 'domain_events'))->toBe($before);
});

it('cizí firma je 404, bez přihlášení 401', function () {
    [$foreign] = Companies::two();

    $this->withToken($this->token)->getJson("/api/companies/{$foreign->id}/account")->assertNotFound();
    $this->flushHeaders()->getJson("/api/companies/{$this->companyId}/account")->assertUnauthorized();
});
