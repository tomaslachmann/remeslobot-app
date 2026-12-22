<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Domain\Subscriptions\Actions\StartSubscription;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\AppProcess;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Subscriptions;

/*
 * Přehled účtu (#1630, story #82): jedna čtecí trasa pro obrazovku Účet. Čte z předplatného, útraty
 * modelu, stropů a stavu firmy; nic nezapisuje. Stropy útraty jsou z konfigurace (100 a 300 Kč),
 * kurz 20 Kč/USD.
 */

uses(CleanDatabase::class);

const ACCOUNT_PATH = '/companies/{company}/account';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $this->owner] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($this->companyId);
});

function accountOf(object $test): TestResponse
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
        'mode' => 'active',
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

it('stav stropu útraty má jeden převod na klíč a jednu definici pozastavených věcí navíc', function () {
    expect(array_map(fn (SpendingCapState $state) => $state->key(), SpendingCapState::cases()))->toBe(['below', 'soft', 'hard'])
        ->and(array_map(fn (SpendingCapState $state) => $state->extrasPaused(), SpendingCapState::cases()))->toBe([false, true, true]);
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

it('úsporný režim z konce zkoušky nebo selhané platby: důvod se vrátí a stav stropu zůstane podle útraty', function (string $reason) {
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter($reason));

    $response = accountOf($this)->assertOk();

    expect($response->json('mode'))->toBe('reduced')
        ->and($response->json('mode_reason'))->toBe($reason)
        ->and($response->json('model_spend.state'))->toBe('below');
    ApiContract::matches($response, 'GET', ACCOUNT_PATH);
})->with(['konec zkoušky' => TrialEndReason::NAME, 'selhaná platba' => PaymentFailedReason::NAME]);

it('útrata minulého měsíce se do měsíčního součtu nepočítá', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    CompanySpends::spent($this->company, '2026-10-31', 500 * CompanySpends::MICRO_USD_PER_CROWN_AT_20);
    CompanySpends::spent($this->company, '2026-11-01', 100 * CompanySpends::MICRO_USD_PER_CROWN_AT_20);

    expect(accountOf($this)->assertOk()->json('model_spend'))
        ->toBe(['spent' => 10_000, 'soft_cap' => 10_000, 'hard_cap' => 30_000, 'state' => 'soft']);
});

it('měsíc se počítá v pásmu firmy: půlnoc v Tokiu už je nový měsíc', function () {
    // 30. 11. 23:30 v Praze je v Tokiu 1. 12. 07:30.
    $this->travelTo(CarbonImmutable::parse('2026-11-30 23:30', 'Europe/Prague'));
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->companyId)->update(['timezone' => 'Asia/Tokyo']);
    $company = Companies::find($this->companyId);
    CompanySpends::rate('2026-11-01', 20_000);
    CompanySpends::spent($company, '2026-11-30', 500 * CompanySpends::MICRO_USD_PER_CROWN_AT_20);
    CompanySpends::spent($company, '2026-12-01', 20 * CompanySpends::MICRO_USD_PER_CROWN_AT_20);

    expect(accountOf($this)->assertOk()->json('model_spend.spent'))->toBe(2_000);
});

it('firma bez předplatného je 404: přehled nic nevymýšlí', function () {
    DB::connection(Connections::OWNER)->table('subscriptions')->where('company_id', $this->companyId)->delete();

    accountOf($this)->assertNotFound();
});

it('se zapnutými platbami: cenový bod bez DPH a s DPH, měna, období a konec zkušebního období', function () {
    Subscriptions::payments();
    ['token' => $this->token, 'company' => $this->companyId] = CompanyDetailsApi::owner($this);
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

it('zapnutí nahradí vylosovanou cenu pilotu jednotnou cenou', function () {
    Subscriptions::payments();
    accountOf($this)->assertOk()->assertJsonPath('payment.price_point', 49_900);
});

it('po zkušebním období řádek platby konec zkušebního období nemá', function () {
    Subscriptions::payments();
    ['token' => $this->token, 'company' => $this->companyId] = CompanyDetailsApi::owner($this);
    expect(Subscriptions::of(Companies::find($this->companyId))->trial_ends_at)->not->toBeNull();

    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->companyId)->update(['mode' => 'active']);

    accountOf($this)->assertOk()->assertJsonPath('payment.price_point', 49_900)->assertJsonPath('payment.trial_ends_at', null);
});

it('chybná konfigurace předplatného zastaví start aplikace', function (array $env, string $key) {
    $process = AppProcess::run("echo 'started';", [], $env);
    expect($process->isSuccessful())->toBeFalse()
        ->and(AppProcess::output($process))->toContain($key);
})->with([
    'překlep v přepínači' => [['SUBSCRIPTION_PAYMENTS_ENABLED' => 'ture'], 'SUBSCRIPTION_PAYMENTS_ENABLED'],
    'bez ceny' => [['SUBSCRIPTION_PAYMENTS_ENABLED' => 'true', 'SUBSCRIPTION_MONTHLY_PRICE' => ''], 'SUBSCRIPTION_MONTHLY_PRICE'],
    'cena v korunách s čárkou' => [['SUBSCRIPTION_PAYMENTS_ENABLED' => 'true', 'SUBSCRIPTION_MONTHLY_PRICE' => '499,00'], 'SUBSCRIPTION_MONTHLY_PRICE'],
    'nulová cena' => [['SUBSCRIPTION_PAYMENTS_ENABLED' => 'true', 'SUBSCRIPTION_MONTHLY_PRICE' => '0'], 'SUBSCRIPTION_MONTHLY_PRICE'],
    'krátký otisk' => [['SUBSCRIPTION_FREE_PILOT_IDENTITY' => str_repeat('a', 63)], 'SUBSCRIPTION_FREE_PILOT_IDENTITY'],
    'nehexadecimální otisk' => [['SUBSCRIPTION_FREE_PILOT_IDENTITY' => str_repeat('z', 64)], 'SUBSCRIPTION_FREE_PILOT_IDENTITY'],
]);

it('prázdný i chybějící přepínač znamená vypnuté platby', function () {
    $empty = AppProcess::run("var_export(config('subscriptions.payments_enabled'));", [], ['SUBSCRIPTION_PAYMENTS_ENABLED' => '']);
    // false proměnnou v procesu zruší; hodnotu, kterou pak doplní `.env`, smaže skript.
    $missing = AppProcess::run(
        "Illuminate\\Support\\Env::getRepository()->clear('SUBSCRIPTION_PAYMENTS_ENABLED'); var_export((require 'config/subscriptions.php')['payments_enabled']);",
        [],
        ['SUBSCRIPTION_PAYMENTS_ENABLED' => false],
    );

    expect(AppProcess::output($empty))->toBe('false')->and(AppProcess::output($missing))->toBe('false');
});

it('neověřená identita nezíská bezplatný pilot ani při shodě otisku', function () {
    $userId = $this->owner->id;
    $identity = DB::connection(Connections::OWNER)->table('user_identities')->where('user_id', $userId)->where('kind', 'phone');
    $phone = $identity->sole()->identifier;
    expect($identity->update(['verified_at' => null]))->toBe(1);
    config(['subscriptions.free_pilot_identity' => hash_hmac('sha256', "phone:{$phone}", config('app.key'))]);
    $company = Companies::create('Pilot');
    Companies::addMember($company, $this->owner);
    Subscriptions::drawAlways(69_000);

    UserContext::run($userId, fn () => CompanyActions::run($company, StartSubscription::forNewCompany(), actor: Actor::tradesman($company->id, $userId)));

    expect(Subscriptions::of($company)->price_point)->toBe(69_000);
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
