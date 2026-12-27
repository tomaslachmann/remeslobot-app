<?php

use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\AccountDeletion\AccountDeletionReason;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Subscriptions\Actions\RecordArrearsNotice;
use App\Domain\Subscriptions\Actions\RecordFailedPayment;
use App\Domain\Subscriptions\Actions\RestrictUnpaid;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNoticeKinds;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
 * Neprošlá platba předplatného (#320, šev 1): podepsaný webhook fake poskytovatele a upozornění začnou lhůty 7 + 7 dní
 * (zakladatel 23. 12. 2026: „Kratší: 7 + 7 dní“), hodinový příkaz řemeslníka upozorní a po lhůtách firmu převede do úsporného režimu, přijatá platba ji vrátí.
 */

uses(CleanDatabase::class);

const ARREARS_FAILED = 'Platba předplatného neprošla. Zaplať předplatné prosím do 8. března. Když platba nepřijde, od 15. března budu zákazníkům jen potvrzovat příjem zpráv a předávat ti je. Domluvené termíny platí dál.';

const ARREARS_FAILED_FORMAL = 'Platba předplatného neprošla. Zaplaťte předplatné prosím do 8. března. Když platba nepřijde, od 15. března budu zákazníkům jen potvrzovat příjem zpráv a předávat vám je. Domluvené termíny platí dál.';

const ARREARS_OVERDUE = 'Předplatné pořád není zaplacené, i když mělo být do 8. března. Když platba nepřijde, od 15. března budu zákazníkům jen potvrzovat příjem zpráv a předávat ti je. Domluvené termíny platí dál.';

const ARREARS_RESTRICTED = 'Předplatné není zaplacené, takže zákazníkům teď jen potvrdím příjem zpráv a předám ti je. Domluvené termíny platí dál. Jakmile platba přijde, pojedu zase naplno.';

const ARREARS_RESTORED = 'Platba předplatného přišla, díky. Zákazníkům zase odpovídám naplno.';

const ARREARS_CAPPED = 'Platba předplatného přišla, díky. Můj měsíční objem je ale vyčerpaný, takže do konce měsíce zákazníkům dál jen potvrdím příjem zpráv a předám ti je; začátkem dalšího měsíce zase pojedu naplno.';

/** Rok předplatného s DPH v haléřích. */
const ARREARS_YEAR = 603_790;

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

/** Neprošlá platba 1. 3., upozornění do hodiny a po lhůtách 15. 3. v 10:00 úsporný režim. */
function arrearsRestricted(): void
{
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsRun('2027-03-15 10:00');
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
        ->toEqual([['gateway' => 'fake', 'unpaid_since' => '2027-03-01', 'version' => 2]])
        ->and(array_column(CompanyActions::events($this->company, 'subscription.arrears_notified'), 'payload'))
        ->toEqual([['due_on' => '2027-03-08', 'restricted_from' => '2027-03-15', 'version' => 3]])
        ->and(DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', RecordArrearsNotice::class)->count())->toBe(1);
});

it('po splatnosti přijde druhé upozornění a 7 dní po ní úsporný režim, vždy ve dnech firmy a jen jednou', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsRun('2027-03-08 23:59');
    expect(arrearsTexts())->toBe([ARREARS_FAILED]);

    arrearsRun('2027-03-09 00:00');
    arrearsRun('2027-03-14 23:59');
    expect(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_OVERDUE])
        ->and(arrearsMode())->toBe([CompanyMode::Active, null]);

    arrearsRun('2027-03-15 00:00');
    arrearsRun('2027-03-15 01:00');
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
        ->and(arrearsTexts()[0])->toContain('do 27. dubna', 'od 4. května');
});

it('platba před koncem lhůt je ukončí a do úsporného režimu firma nepřejde', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsAt('2027-03-05 12:00');
    arrearsPay('2027-03-05 12:00');
    arrearsRun('2027-03-15 10:00');

    expect(Subscriptions::of($this->company))->unpaid_since->toBeNull()->payment_failed_at->toBeNull()
        ->and(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED]);

    // Po platbě nebylo co říct; opakovaný webhook nic nepřidá, ani když firmu mezitím drží strop.
    CompanySpends::spentToday($this->company, 300);
    arrearsPay('2027-03-05 12:00');
    expect(arrearsTexts())->toBe([ARREARS_FAILED]);
});

it('po zaplacení se firma vrátí mezi platící, i ze zkušebního období, a opakovaný webhook nic nezdvojí', function (string $before) {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['mode' => $before]);
    arrearsRestricted();
    arrearsAt('2027-04-02 12:00');
    arrearsPay('2027-04-02 12:00');
    arrearsPay('2027-04-02 12:00');
    arrearsRun('2027-04-02 13:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_RESTRICTED, ARREARS_RESTORED])
        ->and(array_column(array_column(CompanyActions::events($this->company, 'company.reduced_mode_switched'), 'payload'), 'mode'))->toBe(['reduced', 'active']);
})->with(['active', 'trial']);

it('další neprošlá platba po zaplacení začne nové lhůty', function () {
    arrearsRestricted();
    arrearsPay('2027-03-15 11:00');
    arrearsAt('2027-04-29 12:00');
    arrearsFail('2027-04-29 11:30', 'pay_2');
    arrearsRun('2027-04-29 13:00');
    arrearsRun('2027-05-12 10:00');
    expect(arrearsMode()[0])->toBe(CompanyMode::Active);

    arrearsRun('2027-05-13 10:00');
    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'payment_failed']);
});

it('neprošlá platba s okamžikem z budoucnosti jde zrušit platbou, která přijde před ním', function () {
    arrearsFail('2027-03-01 09:30');
    arrearsAt('2027-03-01 09:10');
    arrearsPay('2027-03-01 09:10');

    expect(Subscriptions::of($this->company)->unpaid_since)->toBeNull();
});

it('hlášení o pokusu z doby před poslední platbou nic nezmění', function () {
    arrearsAt('2027-03-01 12:00');
    arrearsPay('2027-03-01 11:00');
    arrearsFail('2027-03-01 09:00');
    arrearsFail('2027-03-01 11:00', 'pay_2');

    expect(Subscriptions::of($this->company)->unpaid_since)->toBeNull();
});

it('platba starší než neprošlá platba, která zaplacené období neprodlouží, lhůty nechá běžet', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsPay('2027-01-20 09:00', 'pay_0');
    arrearsRun('2027-03-15 10:00');

    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'payment_failed']);
});

it('zaplacený rok platí v kterémkoli pořadí webhooků: lhůty začnou až po jeho konci', function (bool $paidFirst) {
    $year = arrearsBody(FakeGateway::PAID, '2027-03-01 09:00', 'pay_year', ['billing_period' => YearlyBilling::NAME, 'amount' => ARREARS_YEAR]);
    arrearsAt('2027-03-01 09:10');
    if ($paidFirst) {
        arrearsPost($year);
    }
    arrearsFail('2027-03-01 09:05');
    arrearsRun('2027-03-01 10:00');
    if (! $paidFirst) {
        arrearsPost($year);
    }
    arrearsRun('2027-03-29 10:00');

    $subscription = Subscriptions::of($this->company);
    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and($subscription->unpaid_since->equalTo($subscription->paid_period_end))->toBeTrue()
        ->and($subscription->arrears_notified_at)->toBeNull();

    arrearsRun('2028-03-01 10:00');
    expect(implode(' ', arrearsTexts()))->toContain('do 8. března', 'od 15. března')
        ->and(arrearsMode()[0])->toBe(CompanyMode::Active);
})->with(['platba první' => true, 'neprošlá platba první' => false]);

it('zaplacený rok doručený až v úsporném režimu firmu vrátí', function () {
    arrearsRestricted();
    arrearsPost(arrearsBody(FakeGateway::PAID, '2027-03-01 08:00', 'pay_year', ['billing_period' => YearlyBilling::NAME, 'amount' => ARREARS_YEAR]));
    arrearsRun('2027-03-15 11:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_RESTRICTED, ARREARS_RESTORED]);
});

it('bez upozornění úsporný režim nezačne: po výpadku příkazu nejdřív upozorní a lhůty běží od něj', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsAt('2027-04-20 10:00');
    expect(CompanyActions::run($this->company, new RestrictUnpaid($this->subscriptionId))->data['switched'])->toBeFalse();

    arrearsRun('2027-04-20 10:00');
    arrearsRun('2027-05-03 23:59');
    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts()[0])->toContain('do 27. dubna', 'od 4. května');

    arrearsRun('2027-05-04 00:00');
    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'payment_failed']);
});

it('upozornění, které nikdo nedostal, lhůty nespustí a další běh ho zopakuje', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsAt('2027-03-01 10:00');
    app()->instance(ArrearsNoticeKinds::class, new ArrearsNoticeKinds([]));
    test()->artisan('subscriptions:unpaid')->assertFailed();
    expect(Subscriptions::of($this->company)->arrears_notified_at)->toBeNull();
    app()->forgetInstance(ArrearsNoticeKinds::class);

    arrearsRun('2027-03-20 10:00');
    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toHaveCount(1)
        ->and(arrearsTexts()[0])->toContain('do 27. března', 'od 3. dubna');
});

it('firmu bez aktivního člena nikdo neupozorní, a proto do úsporného režimu nepřejde', function () {
    DB::connection(Connections::OWNER)->table('memberships')->where('company_id', $this->company->id)->delete();
    arrearsRestricted();

    expect(arrearsMode())->toBe([CompanyMode::Active, null]);
});

it('lhůty začnou až po konci toho, co má firma zaplacené nebo zdarma', function (string $column) {
    $start = $column === 'paid_period_end' ? ['paid_period_start' => '2027-02-20 09:00+01'] : [];
    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update([...$start, $column => '2027-03-20 09:00+01']);
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-20 08:00');
    expect(arrearsTexts())->toBe([]);

    arrearsRun('2027-03-20 10:00');
    expect(arrearsTexts()[0])->toContain('do 27. března', 'od 3. dubna');
})->with(['paid_period_end', 'trial_ends_at']);

it('převod po platbě zapsané těsně předtím nic nezmění', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsAt('2027-03-15 10:00');
    arrearsPay('2027-03-15 09:59');

    expect(CompanyActions::run($this->company, new RestrictUnpaid($this->subscriptionId))->data['switched'])->toBeFalse()
        ->and(arrearsMode()[0])->toBe(CompanyMode::Active);
});

it('převod před koncem lhůt nic nezmění', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    arrearsAt('2027-03-14 23:00');

    expect(CompanyActions::run($this->company, new RestrictUnpaid($this->subscriptionId))->data['switched'])->toBeFalse();
});

it('souběh platby s převodem do úsporného režimu nechá firmu platící', function () {
    // Procesy mají skutečný čas: lhůty posunuté tak, aby v něm už uplynuly.
    test()->travelBack();
    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['payment_failed_at' => now()->subDays(60), 'unpaid_since' => now()->subDays(60), 'arrears_notified_at' => now()->subDays(60)]);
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
        AppProcess::waitUntilBlocked('arrears_test', 2, $processes, seconds: 30);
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
    arrearsRestricted();
    $leave = SwitchReducedMode::leave(PaymentFailedReason::NAME);
    expect(CompanyActions::run($this->company, $leave)->data['switched'])->toBeTrue();

    arrearsRun('2027-03-15 11:00');
    expect(arrearsMode())->toBe([CompanyMode::Active, null]);

    arrearsPay('2027-03-15 11:00');
    expect(CompanyActions::run($this->company, $leave)->data['switched'])->toBeFalse()
        ->and(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_RESTRICTED]);
});

it('platba nezruší tvrdý strop útraty a Bára to řekne', function () {
    arrearsFail('2027-03-01 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    arrearsRun('2027-03-01 12:00');
    arrearsPay('2027-03-01 12:00');

    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'hard_cap'])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_CAPPED])
        ->and(Subscriptions::of($this->company)->unpaid_since)->toBeNull();
});

it('platbu v ochranné lhůtě účtu ke smazání opakovaný webhook po obnovení neohlásí', function () {
    arrearsFail('2027-03-01 09:00');
    arrearsRun('2027-03-01 10:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    arrearsPay('2027-03-01 10:00');
    CompanyActions::run($this->company, SwitchReducedMode::leave(AccountDeletionReason::NAME));
    arrearsPay('2027-03-01 10:00');

    expect(arrearsTexts())->toBe([ARREARS_FAILED]);
});

it('nový člen firmy, které se místo nezaplacení ukazuje účet ke smazání, větu o úsporném režimu nedostane', function () {
    arrearsRestricted();
    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague, 'member');
    arrearsRun('2027-03-15 11:00');

    expect(arrearsMode())->toBe([CompanyMode::Reduced, 'account_deletion'])
        ->and(arrearsTexts($colleague->id))->toBe([]);
});

it('firmě nad tvrdým stropem útraty Bára po platbě řekne, že přišla a proč šetří dál', function () {
    arrearsRestricted();
    CompanySpends::spentToday($this->company, 300);
    arrearsPay('2027-03-15 10:00');

    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_RESTRICTED, ARREARS_CAPPED]);

    // Další měsíc strop nedrží, ale opakovaný webhook téže platby druhou, jinou větu nepřipíše.
    arrearsAt('2027-04-01 10:00');
    arrearsPay('2027-03-15 10:00');
    expect(arrearsTexts())->toBe([ARREARS_FAILED, ARREARS_RESTRICTED, ARREARS_CAPPED]);
});

it('s vypnutými platbami příkaz neupozorní ani firmu nepřevede', function () {
    arrearsFail('2027-03-01 09:00');
    Subscriptions::payments(false);
    arrearsRun('2027-03-29 10:00');
    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts())->toBe([]);

    // Po zapnutí nejdřív upozornění, ne rovnou úsporný režim.
    Subscriptions::payments();
    arrearsRun('2027-03-29 11:00');
    expect(arrearsMode())->toBe([CompanyMode::Active, null])
        ->and(arrearsTexts()[0])->toContain('do 5. dubna', 'od 12. dubna');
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
    arrearsRestricted();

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
