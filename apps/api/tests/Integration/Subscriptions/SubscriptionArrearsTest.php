<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Subscriptions\Actions\RecordFailedPayment;
use App\Domain\Subscriptions\Actions\RestrictUnpaid;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Outbound;
use Tests\Support\Subscriptions;

/*
 * Neprošlá platba předplatného (#320, šev 1): podepsaný webhook fake poskytovatele začne lhůty 14 + 14 dní (zakladatel
 * 5. 11. 2026), hodinový příkaz řemeslníka upozorní a po lhůtách firmu převede do úsporného režimu, přijatá platba ji vrátí.
 */

uses(CleanDatabase::class);

const ARREARS_FAILED = 'Platba předplatného neprošla. Zaplať předplatné prosím do 15. března. Když platba nepřijde, od 29. března budu zákazníkům jen potvrzovat příjem zpráv a předávat ti je. Domluvené termíny platí dál.';

const ARREARS_FAILED_FORMAL = 'Platba předplatného neprošla. Zaplaťte předplatné prosím do 15. března. Když platba nepřijde, od 29. března budu zákazníkům jen potvrzovat příjem zpráv a předávat vám je. Domluvené termíny platí dál.';

const ARREARS_OVERDUE = 'Předplatné pořád není zaplacené, i když mělo být do 15. března. Když platba nepřijde, od 29. března budu zákazníkům jen potvrzovat příjem zpráv a předávat ti je. Domluvené termíny platí dál.';

const ARREARS_RESTRICTED = 'Předplatné není zaplacené, takže zákazníkům teď jen potvrdím příjem zpráv a předám ti je. Domluvené termíny platí dál. Jakmile platba přijde, pojedu zase naplno.';

const ARREARS_RESTORED = 'Platba předplatného přišla, díky. Zákazníkům zase odpovídám naplno.';

beforeEach(function () {
    Subscriptions::payments();
    config([FakeGateway::SECRET_CONFIG => bin2hex(random_bytes(32))]);
    arrearsAt('2027-03-01 09:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->subscriptionId = Subscriptions::start($this->company)->data['subscription_id'];
    arrearsPaying($this->company);
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
});
afterEach(fn () => Outbound::resetClock());

function arrearsAt(string $local): void
{
    test()->travelTo(CarbonImmutable::parse($local, 'Europe/Prague'));
}

/** Platící firma, které zkušební období už neběží. */
function arrearsPaying(Company $company): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->table('companies')->where('id', $company->id)->update(['mode' => 'active']);
    $owner->table('subscriptions')->where('company_id', $company->id)->update(['trial_ends_at' => null]);
}

/** @param  array<string, mixed>  $overrides */
function arrearsBody(string $type, string $at, string $paymentId = 'pay_1', array $overrides = []): string
{
    $moment = CarbonImmutable::parse($at, 'Europe/Prague')->toIso8601String();

    return json_encode([
        'id' => "evt_{$paymentId}", 'type' => $type, 'payment_id' => $paymentId, 'company_id' => test()->company->id, 'subscription_id' => test()->subscriptionId,
        ...($type === FakeGateway::PAID ? ['billing_period' => MonthlyBilling::NAME, 'amount' => 60_379, 'currency' => 'CZK', 'paid_at' => $moment] : ['failed_at' => $moment]),
        ...$overrides,
    ], JSON_THROW_ON_ERROR);
}

function arrearsPost(string $body): void
{
    test()->call('POST', '/api/webhooks/subscription-payments/fake', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakeGateway::signature($body),
    ], $body)->assertNoContent();
}

function arrearsFail(string $at, string $paymentId = 'pay_1'): void
{
    arrearsPost(arrearsBody(FakeGateway::FAILED, $at, $paymentId));
}

function arrearsPay(string $at, string $paymentId = 'pay_1'): void
{
    arrearsPost(arrearsBody(FakeGateway::PAID, $at, $paymentId));
}

/** Běh hodinového příkazu v daný místní čas. */
function arrearsRun(string $local): void
{
    arrearsAt($local);
    test()->artisan('subscriptions:unpaid')->assertSuccessful();
}

/** @return array{CompanyMode, string|null} */
function arrearsMode(?Company $company = null): array
{
    $fresh = Companies::find(($company ?? test()->company)->id);

    return [$fresh->mode, $fresh->mode_reason];
}

/** @return list<string> */
function arrearsTexts(?string $userId = null): array
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')
        ->where('company_id', test()->company->id)->where('user_id', $userId ?? test()->owner->id)->where('kind', 'text_assistant')
        ->orderBy('seq')->pluck('body')->map(fn (string $body) => json_decode($body, true)['text'])->all();
}

it('neprošlá platba začne lhůty, stav firmy nezmění a každý člen dostane jednou termín a následky', function () {
    $colleague = Companies::user();
    $membership = Companies::addMember($this->company, $colleague, 'member');
    DB::connection(Connections::OWNER)->table('memberships')->where('id', $membership)->update(['address_form' => 'formal']);

    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsRun('2027-03-01 11:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED])
        ->and(arrearsTexts($colleague->id))->toBe([ARREARS_FAILED_FORMAL])
        ->and(array_column(CompanyActions::events($this->company, 'subscription.payment_failed'), 'payload'))
        ->toEqual([['gateway' => 'fake', 'due_on' => '2027-03-15', 'restricted_from' => '2027-03-29', 'version' => 2]]);
});

it('po splatnosti přijde druhé upozornění a 14 dní po ní úsporný režim, vždy ve dnech firmy a jen jednou', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsRun('2027-03-15 23:59');
    expect(arrearsTexts())->toBe([ARREARS_FAILED]);

    arrearsRun('2027-03-16 00:00');
    arrearsRun('2027-03-28 23:59');
    expect(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_OVERDUE])
        ->and(arrearsMode())->toBe([CompanyMode::Active, null]);

    arrearsRun('2027-03-29 00:00');
    arrearsRun('2027-03-29 01:00');
    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_OVERDUE, ARREARS_RESTRICTED])
        ->and(CompanyActions::events($this->company, 'company.reduced_mode_switched'))->toHaveCount(1);
});

it('opakovaný webhook ani další neúspěšný pokus lhůty neposune', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsAt('2027-03-05 09:00');
    arrearsFail('2027-03-01 09:00');
    arrearsFail('2027-03-05 09:00');
    arrearsFail('2027-03-05 09:00', 'pay_2');

    $subscription = Subscriptions::of($this->company);
    expect($subscription->unpaid_since->equalTo(CarbonImmutable::parse('2027-03-01 09:00', 'Europe/Prague')))->toBeTrue()
        ->and($subscription->version)->toBe(2)
        ->and(CompanyActions::events($this->company, 'subscription.payment_failed'))->toHaveCount(1);
});

it('opožděný webhook o neprošlé platbě čas po upozornění nezkrátí', function () {
    arrearsAt('2027-04-20 09:00');
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-04-20 10:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts()[0])->toContain('do 4. května', 'od 18. května');
});

it('platba před koncem lhůt je ukončí a do úsporného režimu firma nepřejde', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsAt('2027-03-10 12:00');
    arrearsPay('2027-03-10 12:00');
    arrearsRun('2027-03-29 10:00');

    expect(Subscriptions::of($this->company))->unpaid_since->toBeNull()->payment_failed_at->toBeNull()
        ->and(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED]);
});

it('po zaplacení se firma vrátí mezi platící, i ze zkušebního období, a opakovaný webhook nic nezdvojí', function (string $before) {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['mode' => $before]);
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-29 10:00');
    arrearsAt('2027-04-02 12:00');
    arrearsPay('2027-04-02 12:00');
    arrearsPay('2027-04-02 12:00');
    arrearsRun('2027-04-02 13:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_RESTRICTED, ARREARS_RESTORED])
        ->and(array_column(array_column(CompanyActions::events($this->company, 'company.reduced_mode_switched'), 'payload'), 'mode'))->toBe(['reduced', 'active']);
})->with(['active', 'trial']);

it('další neprošlá platba po zaplacení začne nové lhůty', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-29 10:00');
    arrearsPay('2027-03-29 11:00');
    arrearsAt('2027-04-29 12:00');
    arrearsFail('2027-04-29 11:30', 'pay_2');
    arrearsRun('2027-05-26 10:00');
    expect(arrearsMode()[0])->toBe(CompanyMode::Active);

    arrearsRun('2027-05-27 10:00');
    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'payment_failed']);
});

it('hlášení o pokusu z doby před poslední platbou nic nezmění', function () {
    arrearsAt('2027-03-01 12:00');
    arrearsPay('2027-03-01 11:00');
    arrearsFail('2027-03-01 09:00');
    arrearsFail('2027-03-01 11:00', 'pay_2');

    expect(Subscriptions::of($this->company)->unpaid_since)->toBeNull();
});

it('platba starší než neprošlá platba, doručená až po ní, lhůty neukončí', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsPay('2027-02-01 09:00', 'pay_0');

    expect(Subscriptions::of($this->company)->unpaid_since)->not->toBeNull();
});

it('lhůty začnou až po konci toho, co má firma zaplacené nebo zdarma', function (string $column) {
    $start = $column === 'paid_period_end' ? ['paid_period_start' => '2027-02-20 09:00+01'] : [];
    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update([...$start, $column => '2027-03-20 09:00+01']);
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-20 08:00');
    expect(arrearsTexts())->toBe([]);

    arrearsRun('2027-03-20 10:00');
    expect(arrearsTexts()[0])->toContain('do 3. dubna', 'od 17. dubna');
})->with(['paid_period_end', 'trial_ends_at']);

it('převod po platbě zapsané těsně předtím nic nezmění', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsAt('2027-03-29 10:00');
    arrearsPay('2027-03-29 09:59');

    expect(CompanyActions::run($this->company, new RestrictUnpaid($this->subscriptionId))->data['switched'])->toBeFalse()
        ->and(arrearsMode()[0])->toBe(CompanyMode::Active);
});

it('převod před koncem lhůt nic nezmění', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsAt('2027-03-28 23:00');

    expect(CompanyActions::run($this->company, new RestrictUnpaid($this->subscriptionId))->data['switched'])->toBeFalse();
});

it('souběh platby s převodem do úsporného režimu nechá firmu platící', function () {
    // Procesy mají skutečný čas: lhůty posunuté tak, aby v něm už uplynuly.
    test()->travelBack();
    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['payment_failed_at' => now()->subDays(60), 'unpaid_since' => now()->subDays(60)]);
    $body = arrearsBody(FakeGateway::PAID, now()->toIso8601String());
    $boot = "Illuminate\\Support\\Facades\\DB::statement(\"set application_name = 'arrears_test'\"); config(['subscriptions.payments_enabled' => true, 'subscriptions.monthly_price' => 49900, 'subscriptions.fake_gateway_secret' => \$argv[1]]);";
    $pay = $boot.<<<'PHP'
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $argv[3]];
        echo $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create('/api/webhooks/subscription-payments/fake', 'POST', [], [], [], $server, $argv[2]))->getStatusCode();
        PHP;
    $restrict = $boot.<<<'PHP'
        $result = $app->make(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[2]), new App\Domain\Subscriptions\Actions\RestrictUnpaid($argv[3]));
        echo $result->ok() ? 204 : 500;
        PHP;
    $secret = config(FakeGateway::SECRET_CONFIG);

    $owner = DB::connection(Connections::OWNER);
    $processes = [];
    $owner->beginTransaction();
    try {
        $owner->select('select id from subscriptions where id = ? for no key update', [$this->subscriptionId]);
        $processes[] = AppProcess::start($restrict, [$secret, $this->company->id, $this->subscriptionId]);
        $processes[] = AppProcess::start($pay, [$secret, $body, FakeGateway::signature($body)]);
        AppProcess::waitUntilBlocked('arrears_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect(trim($process->getOutput()))->toBe('204', AppProcess::output($process));
    }

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(Subscriptions::of($this->company)->unpaid_since)->toBeNull();
});

it('ruční návrat provozovatelem příkaz nezruší a pozdější platba na něj naváže', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-29 10:00');
    $leave = SwitchReducedMode::leave(PaymentFailedReason::NAME);
    expect(CompanyActions::run($this->company, $leave)->data['switched'])->toBeTrue();

    arrearsRun('2027-03-29 11:00');
    expect(arrearsMode())->toBe([CompanyMode::Active, null]);

    arrearsPay('2027-03-29 11:00');
    expect(CompanyActions::run($this->company, $leave)->data['switched'])->toBeFalse()
        ->and(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_RESTRICTED]);
});

it('platba nezruší tvrdý strop útraty', function () {
    arrearsFail('2027-03-01 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    arrearsAt('2027-03-02 09:00');
    arrearsPay('2027-03-02 09:00');

    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'hard_cap'])
        ->and(Subscriptions::of($this->company)->unpaid_since)->toBeNull();
});

it('firmě nad tvrdým stropem útraty Bára po platbě neslíbí, že jede naplno', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-29 10:00');
    CompanySpends::spentToday($this->company, 300);
    arrearsPay('2027-03-29 10:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_RESTRICTED]);
});

it('s vypnutými platbami příkaz neupozorní ani firmu nepřevede', function () {
    arrearsFail('2027-03-01 09:00');
    Subscriptions::payments(false);
    arrearsRun('2027-03-29 10:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([]);
});

it('zpráva zákazníkovi zařazená před úsporným režimem z neprošlé platby odejde', function () {
    Outbound::registerTestModules();
    Outbound::at('2027-03-30 10:00');
    Outbound::initiated($this->company);
    CompanyActions::run($this->company, SwitchReducedMode::enter(PaymentFailedReason::NAME));

    Outbound::dispatch('2027-03-30 10:30');

    expect(Outbound::sms())->toHaveCount(1);
});

it('neprošlá platba jedné firmy se druhé netýká', function () {
    $other = Companies::create('Novák elektro');
    $otherSubscriptionId = Subscriptions::start($other)->data['subscription_id'];
    arrearsPaying($other);
    Log::spy();

    arrearsPost(arrearsBody(FakeGateway::FAILED, '2027-03-01 09:00', overrides: ['subscription_id' => $otherSubscriptionId]));
    Log::shouldHaveReceived('critical')->once();
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-29 10:00');

    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(arrearsMode($other))->toBe([CompanyMode::Active, null])
        ->and(Subscriptions::of($other)->unpaid_since)->toBeNull()
        ->and(fn () => CompanyActions::run($this->company, new RecordFailedPayment($otherSubscriptionId, 'fake', '2027-03-01T09:00:00+01:00')))->toThrow(ModelNotFoundException::class)
        ->and(fn () => CompanyActions::run($this->company, new RestrictUnpaid($otherSubscriptionId)))->toThrow(ModelNotFoundException::class);
});

it('neúplné hlášení o neprošlé platbě potvrdí, nic nezmění a zapíše critical', function (array $overrides) {
    Log::spy();
    arrearsPost(arrearsBody(FakeGateway::FAILED, '2027-03-01 09:00', overrides: $overrides));

    Log::shouldHaveReceived('critical')->once();
    expect(Subscriptions::of($this->company)->unpaid_since)->toBeNull();
})->with([
    'bez okamžiku' => [['failed_at' => null]],
    'bez ID platby' => [['payment_id' => '']],
    'předplatné není UUID' => [['subscription_id' => 'neni-uuid']],
]);

it('neprošlou platbu ani převod nezapíše řemeslník', function () {
    $actor = Actor::tradesman($this->company->id, $this->owner->id);

    expect(CompanyActions::run($this->company, new RecordFailedPayment($this->subscriptionId, 'fake', '2027-03-01T09:00:00+01:00'), actor: $actor)->rejectionCode(''))->toBe('system_required')
        ->and(CompanyActions::run($this->company, new RestrictUnpaid($this->subscriptionId), actor: $actor)->rejectionCode(''))->toBe('system_required');
});

it('databáze drží okamžik neprošlé platby právě se začátkem lhůt', function () {
    expect(fn () => DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['unpaid_since' => '2027-03-01 09:00+01']))
        ->toThrow(QueryException::class, 'subscriptions_unpaid_check');
});

it('plánovač pouští příkaz každou hodinu na jednom serveru', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'subscriptions:unpaid')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->onOneServer)->toBeTrue();
});
