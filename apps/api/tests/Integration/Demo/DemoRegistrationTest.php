<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Actor;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Demo\DemoGuard;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\RenameUser;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Demo\DemoCompany;
use Tests\Support\Users\SignIns;

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 08:15', 'UTC'));
    $this->phone = SignIns::freshPhone();
});

/** Přepne pojistku místní ukázky: prostředí a ovladač SMS. */
function demoGuardSetTo(string $environment, string $smsDriver = 'fake'): void
{
    app()->instance('env', $environment);
    Config::set('sms.driver', $smsDriver);
}

/** @return array{user: string, company: string, token: string} */
function demoRegistered(mixed $test, string $phone): array
{
    $token = (string) SignIns::phone($test, $phone)->assertCreated()->json('token');

    return [
        'user' => (string) app(AccessTokens::class)->userId($token),
        'company' => (string) $test->withToken($token)->getJson('/api/me')->assertOk()->json('companies.0.id'),
        'token' => $token,
    ];
}

/**
 * Dohody firmy: druh, rozsah, parametry a původ. Výchozí dohody vznikají s firmou při každé registraci (#1791).
 *
 * @return list<array{0: string, 1: ?string, 2: array<mixed>, 3: ?string}>
 */
function demoAgreements(string $company): array
{
    return CompanyContext::run($company, fn () => array_map(
        fn (RuleInEffect $rule) => [$rule->kind, $rule->scopeType, $rule->params, $rule->origin?->value],
        app(RulesInEffect::class)->everything(),
    ));
}

/** @return list<array{0: string, 1: string, 2: array<mixed>, 3: string}> výchozí dohody a k nim každá volitelná činnost zapnutá */
function demoDefaultAgreements(): array
{
    return [...DEMO_DEFAULT_AGREEMENTS, ...array_map(
        fn (string $activity): array => ['activity', 'company', ['topic' => $activity, 'enabled' => true], 'default'],
        app(OptionalActivities::class)->names(),
    )];
}

const DEMO_DEFAULT_AGREEMENTS = [
    ['autonomy', 'company', ['level' => 'act', 'topic' => 'appointments'], 'default'],
    ['autonomy', 'company', ['level' => 'act', 'topic' => 'invoice_facts'], 'default'],
    ['autonomy', 'company', ['level' => 'act', 'topic' => 'messages'], 'default'],
    ['autonomy', 'company', ['level' => 'act', 'topic' => 'message_receipts'], 'default'],
    ['autonomy', 'company', ['level' => 'act', 'topic' => 'quote_follow_ups'], 'default'],
    ['autonomy', 'company', ['level' => 'ask', 'topic' => 'papers'], 'default'],
    ['customer_replies', 'company', ['show_first' => false], 'default'],
];

function demoUserName(string $user): ?string
{
    return UserContext::run($user, fn () => User::query()->whereKey($user)->value('name'));
}

it('místní registrace založí Josefa Nováka s podlahářskou firmou a rozhovor vidí ukázkové termíny', function () {
    demoGuardSetTo('local');
    $account = demoRegistered($this, $this->phone);
    app()->instance('env', 'testing');

    expect(demoUserName($account['user']))->toBe('Josef Novák')
        ->and(DemoCompany::records($account['company']))->toMatchArray(['people' => 2, 'jobs' => 2, 'appointments' => 3, 'prices' => 3])
        ->and(demoAgreements($account['company']))->toEqualCanonicalizing(demoDefaultAgreements());
    $this->withToken($account['token'])->getJson('/api/companies/'.$account['company'])->assertOk()->assertJsonPath('name', 'Podlahy Josef Novák');
    $brief = CompanyContext::run($account['company'], fn () => app(TurnContext::class)->companyBrief(Company::current()));
    expect($brief)->toStartWith("Firma: Podlahy Josef Novák\nObor: podlahy\n\nParťák:")
        ->not->toContain('Region:')
        ->and(CompanyContext::run($account['company'], fn () => [TradesmanProfile::accountName($account['user']), TradesmanProfile::ownerName($account['company'])]))->toBe(['Josef Novák', 'Josef Novák']);

    $block = DemoCompany::askAboutDay($this, $account['company'], $account['user'], $account['token'], '2026-11-09');
    expect($block['slots']['appointments'])->toHaveCount(1)
        ->and($block['slots']['appointments'][0])->toMatchArray(['start' => '2026-11-09T10:00:00+01:00', 'customer' => 'Jana Nováková', 'job' => 'Pokládka vinylu']);
});

it('skutečná registrace mimo pojistku zůstane se zástupným názvem a bez ukázkových dat', function (string $environment, string $smsDriver) {
    SignIns::requestCode($this, $this->phone)->assertStatus(202);
    $code = SignIns::lastCode($this->phone);
    demoGuardSetTo($environment, $smsDriver);
    expect(DemoGuard::allows())->toBeFalse();

    $token = (string) SignIns::withCode($this, $this->phone, $code, SignIns::CONSENTS)->assertCreated()->json('token');

    $user = (string) app(AccessTokens::class)->userId($token);
    $company = (string) $this->withToken($token)->getJson('/api/me')->assertOk()->json('companies.0.id');
    $this->withToken($token)->getJson("/api/companies/{$company}")->assertOk()->assertJsonPath('name', 'Moje firma');
    expect(demoUserName($user))->toBeNull()
        ->and(DemoCompany::records($company))->toMatchArray(['people' => 0, 'jobs' => 0, 'appointments' => 0, 'prices' => 0])
        ->and(demoAgreements($company))->toEqualCanonicalizing(demoDefaultAgreements());
})->with([
    'produkce s falešnou SMS' => ['production', 'fake'],
    'test s falešnou SMS' => ['testing', 'fake'],
    'místně se skutečnou SMS' => ['local', 'real'],
    'produkce se skutečnou SMS' => ['production', 'real'],
]);

it('druhé přihlášení ukázková data nezdvojí ani další den', function () {
    demoGuardSetTo('local');
    $account = demoRegistered($this, $this->phone);
    $first = DemoCompany::records($account['company']);

    $this->travelTo(CarbonImmutable::parse('2026-11-10 08:15', 'UTC'));
    SignIns::phone($this, $this->phone, [])->assertOk();

    // Nové přihlášení je nové zařízení (#515): přibude jen jedno oznámení v rozhovoru (1 vyvolání a 1 událost), ukázková data ne.
    $second = DemoCompany::records($account['company']);
    expect($second)->toBe([...$first, 'invocations' => $first['invocations'] + 1, 'events' => $first['events'] + 1]);
});

it('selhání ukázky shodí celou registraci a nenechá účet napůl', function (string $failing) {
    $limit = new class($failing) implements HardLimit
    {
        public bool $on = true;

        /** @param class-string<Action> $failing */
        public function __construct(private readonly string $failing) {}

        public function check(Actor $actor, Action $action): ?string
        {
            return $this->on && $action instanceof $this->failing ? 'Teď ne.' : null;
        }
    };
    app()->bind('test.limit', fn () => $limit);
    app()->tag('test.limit', ActionsServiceProvider::HARD_LIMITS);
    demoGuardSetTo('local');

    SignIns::requestCode($this, $this->phone)->assertStatus(202);
    $code = SignIns::lastCode($this->phone);
    SignIns::withCode($this, $this->phone, $code, SignIns::CONSENTS)->assertServerError();

    expect(DB::scalar('select public.find_user_id_by_phone(?)', [PhoneNumbers::normalize($this->phone)]))->toBeNull();

    // Kód se nespotřeboval, opakování po odstranění příčiny založí celý účet.
    $limit->on = false;
    $token = (string) SignIns::withCode($this, $this->phone, $code, SignIns::CONSENTS)->assertCreated()->json('token');
    $company = (string) $this->withToken($token)->getJson('/api/me')->assertOk()->json('companies.0.id');
    expect(DemoCompany::records($company))->toMatchArray(['jobs' => 2, 'appointments' => 3, 'prices' => 3]);
})->with([
    'pojmenování firmy' => [RenameCompany::class],
    'obor firmy' => [SetTradeAndRegion::class],
    'ceník' => [AddPriceListItem::class],
    'poslední krok, zápis domluveného termínu' => [RecordAgreedAppointment::class],
]);

it('demo:seed pojmenuje existující účet a opakování už nic nepřejmenuje', function () {
    $account = demoRegistered($this, $this->phone);
    expect(demoUserName($account['user']))->toBeNull();

    demoGuardSetTo('local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->expectsOutputToContain('Podlahy Josef Novák')->assertSuccessful();
    $first = DemoCompany::records($account['company']);
    $version = CompanyContext::run($account['company'], fn () => Company::current()->version);

    expect(demoUserName($account['user']))->toBe('Josef Novák')
        ->and(CompanyContext::run($account['company'], fn () => Company::current()->name))->toBe('Podlahy Josef Novák')
        ->and(CompanyContext::run($account['company'], fn () => Company::current()->trade))->toBe('podlahy')
        ->and($first)->toMatchArray(['jobs' => 2, 'appointments' => 3, 'prices' => 3]);

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    expect(DemoCompany::records($account['company']))->toBe($first)
        ->and(CompanyContext::run($account['company'], fn () => Company::current()->version))->toBe($version);

    $this->travelTo(CarbonImmutable::parse('2026-11-10 08:15', 'UTC'));
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    expect(DemoCompany::records($account['company'])['appointments'])->toBe(6)
        ->and(CompanyContext::run($account['company'], fn () => Company::current()->version))->toBe($version);
});

it('demo:seed na místně zaregistrovaném účtu jméno ani název nezapisuje znovu', function () {
    demoGuardSetTo('local');
    $account = demoRegistered($this, $this->phone);
    $version = CompanyContext::run($account['company'], fn () => Company::current()->version);
    $renames = fn () => DB::connection(Connections::OWNER)->table('user_action_invocations')->where('command_type', RenameUser::class)->count();
    expect($renames())->toBe(1);

    $this->artisan('demo:seed', ['--phone' => $this->phone])->expectsOutputToContain('už ukázkové termíny na dnešek má')->assertSuccessful();

    expect($renames())->toBe(1)
        ->and(CompanyContext::run($account['company'], fn () => Company::current()->version))->toBe($version);
});

it('demo:seed na účtu z #570 se jménem a názvem, ale bez oboru doplní obor, region zachová a opakování nic nezmění', function () {
    demoGuardSetTo('local');
    $account = demoRegistered($this, $this->phone);
    $version = fn () => CompanyContext::run($account['company'], fn () => Company::current()->version);
    $profile = fn () => CompanyContext::run($account['company'], fn () => [Company::current()->trade, Company::current()->region]);
    $owner = Actor::tradesman($account['company'], $account['user']);
    expect(app(Actions::class)->run($owner, new SetTradeAndRegion(null, 'Praha', $version()))->ok())->toBeTrue()
        ->and($profile())->toBe([null, 'Praha']);
    $before = $version();

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    expect($profile())->toBe(['podlahy', 'Praha'])
        ->and($version())->toBe($before + 1)
        ->and(CompanyContext::run($account['company'], fn () => Company::current()->name))->toBe('Podlahy Josef Novák');

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    expect($profile())->toBe(['podlahy', 'Praha'])->and($version())->toBe($before + 1);
});
