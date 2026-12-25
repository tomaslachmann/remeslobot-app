<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Http\RateLimits;
use App\Support\Database\TransactionLock;
use App\Support\Network\ClientAddress;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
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
function paidPeriodEvent(Company $company, string $subscriptionId, string $paymentId = 'pay_1', array $overrides = []): string
{
    return json_encode([
        'id' => "evt_{$paymentId}",
        'type' => FakeGateway::PAID,
        'payment_id' => $paymentId,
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
        // Minuty jsou měsíční a platba je nemění; zkušební firma zůstane zkušební i po zaplacení.
        ->and($subscription->minutes_used_month)->toBe($before->minutes_used_month)
        ->and($subscription->minutes_month_start->equalTo($before->minutes_month_start))->toBeTrue()
        ->and(Companies::find($this->company->id)->mode)->toBe(CompanyMode::Trial)
        ->and(CompanyActions::events($this->company, 'subscription.period_paid'))->toEqual([[
            'type' => 'subscription.period_paid',
            'aggregate_id' => $this->subscriptionId,
            'payload' => ['gateway' => 'fake', 'billing_period' => 'month', 'amount' => 60_379, 'currency' => 'CZK', 'period_start' => '2027-03-01', 'period_end' => '2027-04-01', 'version' => 2],
        ]]);
});

it('běžná platba firmy nad tvrdým stropem útraty do rozhovoru nic nenapíše', function () {
    Companies::addMember($this->company, Companies::user());
    CompanySpends::spentToday($this->company, 300);

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertNoContent();

    expect(DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $this->company->id)->count())->toBe(0);
});

it('opakovaný webhook nic nezmění', function () {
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

it('další platba před koncem období prodlouží jeho konec a začátek nechá, po konci začne okamžikem platby', function () {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertNoContent();

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, 'pay_2', ['paid_at' => '2027-03-28T08:00:00+01:00']))->assertNoContent();
    $extended = Subscriptions::of($this->company);
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, 'pay_3', ['paid_at' => '2027-06-10T12:00:00+02:00']))->assertNoContent();
    $late = Subscriptions::of($this->company);

    expect($extended->paid_period_start->equalTo(paymentMoment('2027-03-01 09:00')))->toBeTrue()
        ->and($extended->paid_period_end->equalTo(paymentMoment('2027-05-01 09:00')))->toBeTrue()
        ->and($late->paid_period_start->equalTo(paymentMoment('2027-06-10 12:00')))->toBeTrue()
        ->and($late->paid_period_end->equalTo(paymentMoment('2027-07-10 12:00')))->toBeTrue()
        ->and($late->version)->toBe(4)
        // Událost nese úsek, který platba koupila, ne celé souvislé období.
        ->and(array_map(fn (array $event) => [$event['payload']['period_start'], $event['payload']['period_end']], CompanyActions::events($this->company, 'subscription.period_paid')))
        ->toBe([['2027-03-01', '2027-04-01'], ['2027-04-01', '2027-05-01'], ['2027-06-10', '2027-07-10']]);
});

it('roční platba otevře období na rok', function () {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['billing_period' => YearlyBilling::NAME, 'amount' => 603_790]))->assertNoContent();

    $subscription = Subscriptions::of($this->company);
    expect($subscription->paid_period_start->equalTo(paymentMoment('2027-03-01 09:00')))->toBeTrue()
        ->and($subscription->paid_period_end->equalTo(paymentMoment('2028-03-01 09:00')))->toBeTrue();
});

/**
 * Doručí webhooky souběžně, každý ve vlastním procesu se skutečným commitem: zámek `$lock` drží test ve spojení
 * vlastníka, dokud na něj nečekají všechny. Každé doručení musí skončit 204.
 *
 * @param  list<string>  $bodies
 * @param  list<string>  $bindings
 */
function deliverTogether(array $bodies, string $lock, array $bindings): void
{
    $script = <<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'payment_webhook_test'");
        config(['subscriptions.payments_enabled' => true, 'subscriptions.monthly_price' => 49900, 'subscriptions.fake_gateway_secret' => $argv[2]]);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $argv[3]];
        $request = Illuminate\Http\Request::create('/api/webhooks/subscription-payments/fake', 'POST', [], [], [], $server, $argv[1]);
        echo $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request)->getStatusCode();
        PHP;
    $owner = DB::connection(Connections::OWNER);
    $processes = [];
    $owner->beginTransaction();
    try {
        $owner->select($lock, $bindings);
        foreach ($bodies as $body) {
            $processes[] = AppProcess::start($script, [$body, config(FakeGateway::SECRET_CONFIG), FakeGateway::signature($body)]);
        }
        AppProcess::waitUntilBlocked('payment_webhook_test', count($bodies), $processes);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
            ->and(trim($process->getOutput()))->toBe('204');
    }
}

it('souběžné doručení téhož webhooku otevře období jen jednou', function () {
    $body = paidPeriodEvent($this->company, $this->subscriptionId);

    // Zámek idempotenčního klíče: oba procesy dojdou až k zápisu a čekají na něj spolu.
    deliverTogether([$body, $body], 'select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('idempotency', $this->company->id.':subscription_payment:fake:pay_1')]);

    $subscription = Subscriptions::of($this->company);
    expect($subscription->paid_period_end->equalTo(paymentMoment('2027-04-01 09:00')))->toBeTrue()
        ->and($subscription->version)->toBe(2)
        ->and(CompanyActions::events($this->company, 'subscription.period_paid'))->toHaveCount(1);
});

it('dvě různé platby doručené souběžně otevřou dva měsíce, žádná se neztratí', function () {
    $bodies = [paidPeriodEvent($this->company, $this->subscriptionId), paidPeriodEvent($this->company, $this->subscriptionId, 'pay_2')];

    deliverTogether($bodies, 'select id from subscriptions where id = ? for no key update', [$this->subscriptionId]);

    $subscription = Subscriptions::of($this->company);
    expect($subscription->paid_period_start->equalTo(paymentMoment('2027-03-01 09:00')))->toBeTrue()
        ->and($subscription->paid_period_end->equalTo(paymentMoment('2027-05-01 09:00')))->toBeTrue()
        ->and($subscription->version)->toBe(3)
        ->and(CompanyActions::events($this->company, 'subscription.period_paid'))->toHaveCount(2);
});

it('víc událostí poskytovatele o téže platbě otevře období jednou', function () {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['id' => 'evt_a']))->assertNoContent();
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['id' => 'evt_b']))->assertNoContent();

    expect(Subscriptions::of($this->company)->paid_period_end->equalTo(paymentMoment('2027-04-01 09:00')))->toBeTrue()
        ->and(CompanyActions::events($this->company, 'subscription.period_paid'))->toHaveCount(1);
});

it('táž platba podruhé s jiným obsahem: platí první, poskytovatel dostane 204 a v logu je critical', function () {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertNoContent();
    Log::spy();

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['billing_period' => YearlyBilling::NAME, 'amount' => 603_790]))->assertNoContent();

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context === [
        'gateway' => 'fake', 'payment_id' => 'pay_1', 'company_id' => $this->company->id, 'subscription_id' => $this->subscriptionId, 'amount' => 603_790,
    ]);
    expect(Subscriptions::of($this->company)->paid_period_end->equalTo(paymentMoment('2027-04-01 09:00')))->toBeTrue()
        ->and(Subscriptions::of($this->company)->version)->toBe(2);
});

it('den období v události je den firmy, ne UTC', function () {
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['paid_at' => '2027-02-28T23:30:00+00:00']))->assertNoContent();

    expect(CompanyActions::events($this->company, 'subscription.period_paid')[0]['payload'])->toMatchArray(['period_start' => '2027-03-01', 'period_end' => '2027-04-01']);
});

it('opožděný webhook otevře období od okamžiku platby, ne od doručení', function () {
    $this->travelTo(paymentMoment('2027-05-10 09:00'));

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertNoContent();

    expect(Subscriptions::of($this->company)->paid_period_end->equalTo(paymentMoment('2027-04-01 09:00')))->toBeTrue();
});

it('ID firmy a předplatného velkými písmeny je tatáž firma a tatáž platba', function () {
    $body = paidPeriodEvent($this->company, $this->subscriptionId);
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['company_id' => strtoupper($this->company->id), 'subscription_id' => strtoupper($this->subscriptionId)]))->assertNoContent();
    Log::spy();
    postPaymentWebhook($body)->assertNoContent();

    Log::shouldNotHaveReceived('critical');
    expect(Subscriptions::of($this->company)->version)->toBe(2);
});

it('platba s předplatným jiné firmy nezmění žádnou z nich a v logu je critical', function () {
    Log::spy();
    $other = Companies::create('Novák elektro');
    $otherSubscriptionId = Subscriptions::start($other)->data['subscription_id'];

    postPaymentWebhook(paidPeriodEvent($this->company, $otherSubscriptionId))->assertNoContent();
    postPaymentWebhook(paidPeriodEvent($other, $this->subscriptionId, 'pay_2'))->assertNoContent();
    // Firma, která neexistuje, a předplatné, které neexistuje.
    postPaymentWebhook(paidPeriodEvent($this->company, (string) Str::uuid7(), 'pay_3'))->assertNoContent();
    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, 'pay_4', ['company_id' => (string) Str::uuid7()]))->assertNoContent();

    Log::shouldHaveReceived('critical')->times(4)->withArgs(fn (string $message, array $context) => $context['amount'] === 60_379 && isset($context['subscription_id']));
    foreach ([$this->company, $other] as $company) {
        expect(Subscriptions::of($company)->paid_period_end)->toBeNull()
            ->and(Subscriptions::of($company)->version)->toBe(1)
            ->and(CompanyActions::events($company, 'subscription.period_paid'))->toBe([]);
    }
});

it('akce s předplatným jiné firmy je 404 a nic nezapíše', function () {
    $other = Companies::create('Novák elektro');
    $otherSubscriptionId = Subscriptions::start($other)->data['subscription_id'];
    $payment = new RecordPeriodPayment($otherSubscriptionId, FakeGateway::NAME, MonthlyBilling::NAME, 60_379, 'CZK', '2027-03-01T09:00:00+01:00');

    expect(fn () => CompanyActions::run($this->company, $payment))->toThrow(ModelNotFoundException::class)
        ->and(Subscriptions::of($other)->paid_period_end)->toBeNull();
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
    'bez tajemství, podpis prázdným klíčem' => [function (string $body) {
        config([FakeGateway::SECRET_CONFIG => null]);

        return postPaymentWebhook($body, hash_hmac('sha256', $body, ''));
    }],
    'prázdné tajemství, podpis prázdným klíčem' => [function (string $body) {
        config([FakeGateway::SECRET_CONFIG => '']);

        return postPaymentWebhook($body, hash_hmac('sha256', $body, ''));
    }],
]);

// Produkce nenastartuje s fake službami z `phpunit.xml`, proto proces dostane skutečný scanner i render PDF.
it('v produkci fake poskytovatel není, ani s nastaveným tajemstvím', function (string $environment, string $status) {
    $process = AppProcess::run(<<<'PHP'
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => hash_hmac('sha256', '{}', 'tajemstvi-testu')];
        $request = Illuminate\Http\Request::create('/api/webhooks/subscription-payments/fake', 'POST', [], [], [], $server, '{}');
        echo $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request)->getStatusCode();
        PHP, [], [
        'APP_ENV' => $environment, 'FILES_SCANNER' => 'clamav', 'DOCUMENTS_PDF_RENDERER' => 'typst', 'PORTAL_LINK_KEY' => str_repeat('k', 32), 'SUBSCRIPTION_PAYMENTS_ENABLED' => 'true',
        'SUBSCRIPTION_MONTHLY_PRICE' => '49900', 'SUBSCRIPTION_FAKE_GATEWAY_SECRET' => 'tajemstvi-testu',
    ]);

    expect(trim(AppProcess::output($process)))->toBe($status);
})->with(['produkce' => ['production', '404'], 'mimo produkci' => ['testing', '204']]);

it('nad limitem adresy vrátí 429 a platbu nezapíše', function () {
    RateLimiter::increment(md5(RateLimits::PAYMENT_WEBHOOK.'payment-webhook:address:'.ClientAddress::key('127.0.0.1')), 60, 600);

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId))->assertTooManyRequests();

    expect(Subscriptions::of($this->company)->paid_period_end)->toBeNull();
});

it('s vypnutými platbami ani pro neznámého poskytovatele adresa neexistuje', function () {
    $body = paidPeriodEvent($this->company, $this->subscriptionId);

    postPaymentWebhook($body, uri: '/api/webhooks/subscription-payments/unknown')->assertNotFound();
    Subscriptions::payments(false);
    postPaymentWebhook($body)->assertNotFound();

    expect(Subscriptions::of($this->company)->paid_period_end)->toBeNull();
});

it('jinou událost poskytovatele potvrdí a nic nezmění', function () {
    Log::spy();

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: ['type' => 'payment.refunded']))->assertNoContent();

    Log::shouldNotHaveReceived('critical');
    expect(Subscriptions::of($this->company)->paid_period_end)->toBeNull()
        ->and(Subscriptions::of($this->company)->version)->toBe(1);
});

it('přijatou platbu, která období neotevře, potvrdí, nic nezmění a zapíše critical', function (array $overrides) {
    Log::spy();

    postPaymentWebhook(paidPeriodEvent($this->company, $this->subscriptionId, overrides: $overrides))->assertNoContent();

    Log::shouldHaveReceived('critical')->once();
    expect(Subscriptions::of($this->company)->paid_period_end)->toBeNull()
        ->and(Subscriptions::of($this->company)->version)->toBe(1);
})->with([
    'částka není celé číslo haléřů' => [['amount' => '603.79']],
    'nulová částka' => [['amount' => 0]],
    'záporná částka' => [['amount' => -60_379]],
    'haléř pod cenou' => [['amount' => 60_378]],
    'haléř nad cenou' => [['amount' => 60_380]],
    'cena bez DPH' => [['amount' => 49_900]],
    'roční cena za měsíc' => [['amount' => 603_790]],
    'měsíční cena za rok' => [['billing_period' => YearlyBilling::NAME]],
    'jiná měna' => [['currency' => 'EUR']],
    'neznámé období platby' => [['billing_period' => 'week']],
    'okamžik platby bez posunu' => [['paid_at' => '2027-03-01 09:00']],
    'firma není UUID' => [['company_id' => 'neni-uuid']],
    'předplatné není UUID' => [['subscription_id' => 'neni-uuid']],
    'chybí ID platby' => [['payment_id' => '']],
    'moc dlouhé ID platby' => [['payment_id' => str_repeat('p', 101)]],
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
