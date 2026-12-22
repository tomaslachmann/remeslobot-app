<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Subscriptions;

/*
 * Platba předplatného přes port plateb a fake adaptér (#319, šev 1): podepsaný webhook fake poskytovatele
 * otevře firmě předplacené období. Skutečný poskytovatel se nevolá, nic neodchází ven. Souběžné doručení
 * běží ve vlastních procesech se skutečným commitem, proto Integration s čistou databází.
 */

uses(CleanDatabase::class);

const PAYMENT_WEBHOOK_URI = '/api/webhooks/subscription-payments/fake';

const PAYMENT_WEBHOOK_PATH = '/webhooks/subscription-payments/{gateway}';

beforeEach(function () {
    Subscriptions::payments();
    config([FakeGateway::SECRET_CONFIG => bin2hex(random_bytes(32))]);
    $this->company = Companies::create('Hájek podlahy');
    $this->subscriptionId = Subscriptions::start($this->company)->data['subscription_id'];
});

/**
 * Tělo webhooku přijaté platby, jak ho posílá fake poskytovatel.
 *
 * @param  array<string, mixed>  $overrides
 */
function paidPeriodEvent(Company $company, string $subscriptionId, string $eventId = 'evt_1', array $overrides = []): string
{
    return json_encode([
        'id' => $eventId,
        'type' => FakeGateway::PAID,
        'company_id' => $company->id,
        'subscription_id' => $subscriptionId,
        'billing_period' => MonthlyBilling::NAME,
        'amount' => 60_379,
        'currency' => 'CZK',
        'paid_at' => '2027-03-01T09:00:00+01:00',
        ...$overrides,
    ], JSON_THROW_ON_ERROR);
}

/** Pošle syrové tělo; bez `$signature` s platným podpisem těla, s `false` bez hlavičky podpisu. */
function postPaymentWebhook(string $body, string|false|null $signature = null, string $uri = PAYMENT_WEBHOOK_URI): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($signature !== false) {
        $server['HTTP_X_FAKE_SIGNATURE'] = $signature ?? FakeGateway::signature($body);
    }

    return test()->call('POST', $uri, [], [], [], $server, $body);
}

function paymentMoment(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'Europe/Prague');
}

it('přijatá platba otevře firmě předplacené období od okamžiku platby', function () {
    $before = Subscriptions::of($this->company);

    $response = postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertNoContent();

    ApiContract::matches($response, 'post', PAYMENT_WEBHOOK_PATH);
    $subscription = Subscriptions::of($this->company);
    expect($before->paid_period_start)->toBeNull()
        ->and($before->paid_period_end)->toBeNull()
        ->and($subscription->paid_period_start->equalTo(paymentMoment('2027-03-01 09:00')))->toBeTrue()
        ->and($subscription->paid_period_end->equalTo(paymentMoment('2027-04-01 09:00')))->toBeTrue()
        ->and($subscription->version)->toBe(2)
        // Minuty jsou měsíční a platba je nemění; stav firmy po zaplacení řeší #320.
        ->and($subscription->minutes_used_month)->toBe($before->minutes_used_month)
        ->and($subscription->minutes_month_start->equalTo($before->minutes_month_start))->toBeTrue()
        ->and(Companies::find($this->company->id)->mode)->toBe(CompanyMode::Trial)
        ->and(CompanyActions::events($this->company, 'subscription.period_paid'))->toEqual([[
            'type' => 'subscription.period_paid',
            'aggregate_id' => $this->subscriptionId,
            'payload' => ['gateway' => 'fake', 'billing_period' => 'month', 'amount' => 60_379, 'period_start' => '2027-03-01', 'period_end' => '2027-04-01', 'version' => 2],
        ]]);
});

it('opakovaný webhook se stejnou událostí nic nezmění', function () {
    $body = paidPeriodEvent($this->company, $this->subscriptionId);
    postPaymentWebhook($body)->assertNoContent();
    $first = Subscriptions::of($this->company);

    postPaymentWebhook($body)->assertNoContent();
    postPaymentWebhook($body)->assertNoContent();

    $subscription = Subscriptions::of($this->company);
    expect($subscription->paid_period_end->equalTo($first->paid_period_end))->toBeTrue()
        ->and($subscription->paid_period_start->equalTo($first->paid_period_start))->toBeTrue()
        ->and($subscription->version)->toBe(2)
        ->and(CompanyActions::events($this->company, 'subscription.period_paid'))->toHaveCount(1);
});

it('další platba před koncem období na ně naváže, po konci začne okamžikem platby', function () {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertNoContent();

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, 'evt_2', ['paid_at' => '2027-03-28T08:00:00+01:00']))->assertNoContent();
    $extended = Subscriptions::of($this->company);
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, 'evt_3', ['paid_at' => '2027-06-10T12:00:00+02:00']))->assertNoContent();
    $late = Subscriptions::of($this->company);

    expect($extended->paid_period_start->equalTo(paymentMoment('2027-04-01 09:00')))->toBeTrue()
        ->and($extended->paid_period_end->equalTo(paymentMoment('2027-05-01 09:00')))->toBeTrue()
        ->and($late->paid_period_start->equalTo(paymentMoment('2027-06-10 12:00')))->toBeTrue()
        ->and($late->paid_period_end->equalTo(paymentMoment('2027-07-10 12:00')))->toBeTrue()
        ->and($late->version)->toBe(4);
});

it('roční platba otevře období na rok', function () {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['billing_period' => YearlyBilling::NAME, 'amount' => 603_790]))->assertNoContent();

    $subscription = Subscriptions::of($this->company);
    expect($subscription->paid_period_start->equalTo(paymentMoment('2027-03-01 09:00')))->toBeTrue()
        ->and($subscription->paid_period_end->equalTo(paymentMoment('2028-03-01 09:00')))->toBeTrue();
});

it('souběžné doručení téhož webhooku otevře období jen jednou', function () {
    $body = paidPeriodEvent($this->company, $this->subscriptionId);
    $owner = DB::connection(Connections::OWNER);
    // Zámek idempotenčního klíče drží test, takže oba procesy dojdou až k zápisu a čekají na něj spolu.
    $key = TransactionLock::key('idempotency', $this->company->id.':subscription_payment:fake:evt_1');
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $processes = [];
    try {
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'payment_webhook_test'");
            config(['subscriptions.payments_enabled' => true, 'subscriptions.monthly_price' => 49900, 'subscriptions.fake_gateway_secret' => $argv[2]]);
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $argv[3]];
            $request = Illuminate\Http\Request::create('/api/webhooks/subscription-payments/fake', 'POST', [], [], [], $server, $argv[1]);
            echo $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request)->getStatusCode();
            PHP;
        foreach (range(1, 2) as $ignored) {
            $processes[] = AppProcess::start($script, [$body, config(FakeGateway::SECRET_CONFIG), FakeGateway::signature($body)]);
        }
        AppProcess::waitUntilBlocked('payment_webhook_test', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
            ->and(trim($process->getOutput()))->toBe('204');
    }

    $subscription = Subscriptions::of($this->company);
    expect($subscription->paid_period_end->equalTo(paymentMoment('2027-04-01 09:00')))->toBeTrue()
        ->and($subscription->version)->toBe(2)
        ->and(CompanyActions::events($this->company, 'subscription.period_paid'))->toHaveCount(1);
});

it('platba s předplatným jiné firmy nezmění žádnou z nich', function () {
    $other = Companies::create('Novák elektro');
    $otherSubscriptionId = Subscriptions::start($other)->data['subscription_id'];

    postPaymentWebhook(paidPeriodEvent($this->company, $otherSubscriptionId))->assertNoContent();
    postPaymentWebhook(paidPeriodEvent($other, $this->subscriptionId, 'evt_2'))->assertNoContent();
    // Firma, která neexistuje, a předplatné, které neexistuje.
    postPaymentWebhook(paidPeriodEvent($this->company, (string) Str::uuid7(), 'evt_3'))->assertNoContent();
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, 'evt_4', ['company_id' => (string) Str::uuid7()]))->assertNoContent();

    foreach ([$this->company, $other] as $company) {
        expect(Subscriptions::of($company)->paid_period_end)->toBeNull()
            ->and(Subscriptions::of($company)->version)->toBe(1)
            ->and(CompanyActions::events($company, 'subscription.period_paid'))->toBe([]);
    }
});

it('platba firmy otevře období jen jí', function () {
    $other = Companies::create('Novák elektro');
    Subscriptions::start($other);

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertNoContent();

    expect(Subscriptions::of($this->company)->paid_period_end)->not->toBeNull()
        ->and(Subscriptions::of($other)->paid_period_end)->toBeNull();
});

it('webhook s neplatným podpisem je odmítnut a nic nezapíše', function (Closure $post) {
    $invocations = CompanyActions::count($this->company, 'action_invocations');

    $response = $post(paidPeriodEvent($this->company, $this->subscriptionId))->assertUnauthorized();

    ApiContract::matches($response, 'post', PAYMENT_WEBHOOK_PATH);
    expect(Subscriptions::of($this->company)->paid_period_end)->toBeNull()
        ->and(CompanyActions::count($this->company, 'action_invocations'))->toBe($invocations);
})->with([
    'bez hlavičky podpisu' => [fn (string $body) => postPaymentWebhook($body, false)],
    'prázdný podpis' => [fn (string $body) => postPaymentWebhook($body, '')],
    'podpis jiným tajemstvím' => [fn (string $body) => postPaymentWebhook($body, hash_hmac('sha256', $body, 'jine-tajemstvi'))],
    'podpis jiného těla' => [fn (string $body) => postPaymentWebhook($body, FakeGateway::signature(str_replace('60379', '1', $body)))],
    'bez nastaveného tajemství' => [function (string $body) {
        $signature = FakeGateway::signature($body);
        config([FakeGateway::SECRET_CONFIG => null]);

        return postPaymentWebhook($body, $signature);
    }],
]);

it('s vypnutými platbami ani pro neznámého poskytovatele adresa neexistuje', function () {
    $body = paidPeriodEvent($this->company, $this->subscriptionId);

    postPaymentWebhook($body, uri: '/api/webhooks/subscription-payments/unknown')->assertNotFound();
    Subscriptions::payments(false);
    postPaymentWebhook($body)->assertNotFound();

    expect(Subscriptions::of($this->company)->paid_period_end)->toBeNull();
});

it('podepsaný webhook, který není přijatou platbou období, potvrdí a nic nezmění', function (array $overrides) {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: $overrides))->assertNoContent();

    expect(Subscriptions::of($this->company)->paid_period_end)->toBeNull()
        ->and(Subscriptions::of($this->company)->version)->toBe(1);
})->with([
    'jiná událost poskytovatele' => [['type' => 'payment.failed']],
    'částka není celé číslo haléřů' => [['amount' => '603.79']],
    'nulová částka' => [['amount' => 0]],
    'jiná měna' => [['currency' => 'EUR']],
    'neznámé období platby' => [['billing_period' => 'week']],
    'okamžik platby bez posunu' => [['paid_at' => '2027-03-01 09:00']],
    'firma není UUID' => [['company_id' => 'neni-uuid']],
    'chybí ID události' => [['id' => '']],
]);

it('platbu zapíše jen systém z webhooku, ne řemeslník', function () {
    $owner = Companies::user();
    Companies::addMember($this->company, $owner);
    $payment = new RecordPeriodPayment($this->subscriptionId, FakeGateway::NAME, MonthlyBilling::NAME, 60_379, 'CZK', '2027-03-01T09:00:00+01:00');

    $result = CompanyActions::run($this->company, $payment, actor: Actor::tradesman($this->company->id, $owner->id));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode(''))->toBe('system_required')
        ->and(Subscriptions::of($this->company)->paid_period_end)->toBeNull();
});

it('databáze nepustí předplacené období bez začátku ani s koncem před začátkem', function (array $period) {
    $update = fn () => DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update($period);

    expect($update)->toThrow(QueryException::class, 'subscriptions_paid_period_check');
})->with([
    'jen konec' => [['paid_period_end' => '2027-04-01 09:00+02']],
    'jen začátek' => [['paid_period_start' => '2027-03-01 09:00+01']],
    'konec před začátkem' => [['paid_period_start' => '2027-04-01 09:00+02', 'paid_period_end' => '2027-03-01 09:00+01']],
]);
