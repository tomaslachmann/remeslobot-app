<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\HomeBase\MemberHomeBases;
use App\Domain\Company\Membership;
use App\Domain\Demo\DemoAccount;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Location\GeoPoint;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Users\AccessTokens;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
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
    $this->token = SignIns::newUser($this, $this->phone);
    $this->user = app(AccessTokens::class)->userId($this->token);
    $this->company = $this->withToken($this->token)->getJson('/api/me')->assertOk()->json('companies.0.id');
});

function demoSchedule(string $company, string $user, string $date): array
{
    $start = CarbonImmutable::parse($date, 'Europe/Prague');

    return CompanyContext::run($company, fn () => app(WorkerSchedule::class)->between(
        $user, new TimeRange($start, $start->addDays(8)), Timezone::fromName('Europe/Prague'),
    ));
}

it('na dotaz přes API vrátí blok s dnešním termínem ukázkové firmy', function () {
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    app()->instance('env', 'testing');

    $block = DemoCompany::askAboutDay($this, $this->company, $this->user, $this->token, '2026-11-09');
    expect($block)->toMatchArray(['type' => 'schedule_day'])
        ->and($block['slots']['date'])->toBe('2026-11-09')
        ->and($block['slots']['appointments'])->toHaveCount(1)
        ->and($block['slots']['appointments'][0])->toMatchArray([
            'start' => '2026-11-09T10:00:00+01:00',
            'state' => 'agreed',
            'customer' => 'Jana Nováková',
            'customer_short' => 'Nováková',
            'job' => 'Pokládka vinylu',
        ]);
});

it('určí dnes, zítra a za sedm dní podle pásma firmy a doplní krátká jména', function (string $utc, string $date, string $tomorrow, string $nextWeek) {
    $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    $parts = demoSchedule($this->company, $this->user, $date);
    expect(array_column($parts, 'start'))->toBe([
        $date.'T10:00:00+01:00', $tomorrow.'T13:00:00+01:00', $nextWeek.'T09:00:00+01:00',
    ])->and(array_column($parts, 'customer_short'))->toBe(['Nováková', 'Dvořák', 'Nováková'])
        ->and(array_column($parts, 'state'))->toBe(['agreed', 'agreed', 'agreed']);
})->with([
    'ráno' => ['2026-11-09 05:00', '2026-11-09', '2026-11-10', '2026-11-16'],
    'večer' => ['2026-11-09 22:59:30', '2026-11-09', '2026-11-10', '2026-11-16'],
    'po půlnoci v Praze, před půlnocí v UTC' => ['2026-11-09 23:00:30', '2026-11-10', '2026-11-11', '2026-11-17'],
]);

it('přidá dávku termínů každý nový den i po týdnu bez překryvu a bez zdvojení stálých dat', function () {
    $before = DemoCompany::records($this->company);
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    $first = DemoCompany::records($this->company);
    expect($first)->toMatchArray([
        'people' => $before['people'] + 2, 'jobs' => $before['jobs'] + 2, 'prices' => $before['prices'] + 3,
        'calendar' => 1, 'appointments' => 3,
    ]);

    $this->artisan('demo:seed', ['--phone' => $this->phone])->expectsOutputToContain('už ukázkové termíny na dnešek má')->assertSuccessful();
    expect(DemoCompany::records($this->company))->toBe($first);

    foreach (['2026-11-10' => 6, '2026-11-16' => 9] as $date => $total) {
        $this->travelTo(CarbonImmutable::parse($date.' 08:15', 'UTC'));
        $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
        expect(DemoCompany::records($this->company))->toMatchArray([
            'appointments' => $total, 'people' => $first['people'], 'jobs' => $first['jobs'],
            'prices' => $first['prices'], 'calendar' => $first['calendar'],
        ]);
    }

    foreach (['2026-11-10' => ['10:00', '13:00'], '2026-11-16' => ['09:00', '10:00']] as $date => $times) {
        $parts = array_values(array_filter(demoSchedule($this->company, $this->user, $date), fn (array $part) => str_starts_with($part['start'], $date)));
        expect(array_column($parts, 'start'))->toBe(array_map(fn (string $time) => "{$date}T{$time}:00+01:00", $times))
            ->and($parts[0]['end'] <= $parts[1]['start'])->toBeTrue();
    }
});

it('odmítne nepovolený seed bez zápisů', function (string $scenario, string $message) {
    $phone = $this->phone;
    if ($scenario !== 'environment') {
        app()->instance('env', 'local');
    }
    match ($scenario) {
        'sms' => Config::set('sms.driver', 'real'),
        'email' => Config::set('email.driver', 'ses'),
        'unknown' => $phone = SignIns::freshPhone(),
        'no company' => DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->user)->delete(),
        'not owner' => DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->user)->update(['role' => 'member']),
        default => null,
    };
    $before = DemoCompany::records($this->company);

    $this->artisan('demo:seed', ['--phone' => $phone])->expectsOutput($message)->assertFailed();
    expect(DemoCompany::records($this->company))->toBe($before);
})->with([
    ['environment', 'demo:seed je dostupné jen v APP_ENV=local.'],
    ['sms', 'Pro ukázková data nastav SMS_DRIVER=fake.'],
    ['email', 'Pro ukázková data nastav EMAIL_DRIVER=fake.'],
    ['unknown', 'Tento telefon nemá ověřený účet. Nejdřív se přihlas v simulátoru.'],
    ['no company', 'Pro ukázková data potřebuješ právě jednu firmu, kterou vlastníš.'],
    ['not owner', 'Pro ukázková data potřebuješ právě jednu firmu, kterou vlastníš.'],
]);

it('ponechá existující nastavení kalendáře', function () {
    $settings = fn () => CompanyContext::run($this->company, fn () => CalendarSettings::query()->sole()->getAttributes());
    $result = app(Actions::class)->run(Actor::system($this->company), new SetCalendarSettings(array_fill_keys(range(1, 7), [['08:00', '17:00']]), 90, null));
    expect($result->ok())->toBeTrue();
    $before = $settings();
    app()->instance('env', 'local');

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    expect($settings())->toBe($before);
});

it('zapíše obsazení zítra 8–9 a nepřítomnost od pozítří: Bára nabízí čas za obsazením a pak až po návratu', function () {
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    $survey = new TimeRange(CarbonImmutable::parse('2026-11-12 09:00', 'Europe/Prague'), CarbonImmutable::parse('2026-11-12 10:00', 'Europe/Prague'));
    $offered = CompanyContext::run($this->company, fn () => array_map(
        fn (TimeRange $slot) => $slot->start->setTimezone('Europe/Prague')->format('Y-m-d H:i'),
        app(AlternativeSlots::class)->of($this->user, AppointmentKind::Survey, $survey),
    ));

    // Teď je pondělí 9. 11. 9:15, čas se nabízí od úterý 0:00; v úterý je obsazeno 8–9 a termín 13–14,
    // nepřítomnost je středa až pátek a ukázková firma pracuje všech sedm dní.
    expect($offered)->toBe(['2026-11-10 09:00', '2026-11-14 08:00'])
        ->and(CompanyContext::run($this->company, fn () => [DB::table('busy_times')->count(), DB::table('absences')->count()]))->toBe([1, 1]);
});

it('firma, která dnešní termíny už má, dostane ukázkový kalendář dodatečně', function () {
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    $owner = DB::connection(Connections::OWNER);
    $owner->table('busy_times')->where('company_id', $this->company)->delete();
    $owner->table('absences')->where('company_id', $this->company)->delete();
    $owner->table('action_invocations')->where('company_id', $this->company)->where('idempotency_key', 'demo:seed:appointments:2026-11-09:calendar')->delete();

    $this->artisan('demo:seed', ['--phone' => $this->phone])->expectsOutputToContain('už ukázkové termíny na dnešek má')->assertSuccessful();

    expect(CompanyContext::run($this->company, fn () => [DB::table('busy_times')->count(), DB::table('absences')->count()]))->toBe([1, 1])
        ->and(DemoCompany::records($this->company)['appointments'])->toBe(3);
});

it('ukázkový řemeslník má výchozí místo s pevnou polohou bez geocodingu a opakování ho nezapíše znovu', function () {
    $geocoding = $this->mock(Geocoding::class);
    $geocoding->shouldNotReceive('search');
    $geocoding->shouldNotReceive('place');
    $geocoding->shouldNotReceive('location');
    $member = fn () => CompanyContext::run($this->company, fn () => Membership::activeFor($this->user));
    $point = new GeoPoint(DemoAccount::HOME_BASE_LATITUDE, DemoAccount::HOME_BASE_LONGITUDE);
    app()->instance('env', 'local');

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    $homeBase = $member()->homeBase();
    expect($homeBase)->toEqual(new HomeBase(DemoAccount::HOME_BASE_ADDRESS, point: $point))
        ->and($member()->version)->toBe(2)
        ->and(app(MemberHomeBases::class)->location($this->company, $homeBase))->toEqual($point);

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    expect($member()->version)->toBe(2);
});

it('výchozí místo, které řemeslník řekl sám, ukázka nepřepíše', function () {
    $own = new HomeBase('Dílna, Polní 3, Olomouc');
    expect(app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new SetHomeBase($own, 1))->ok())->toBeTrue();
    $member = fn () => CompanyContext::run($this->company, fn () => Membership::activeFor($this->user));
    app()->instance('env', 'local');

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    expect($member()->homeBase())->toEqual($own)
        ->and($member()->version)->toBe(2);
});

/** @return array<string, array{level: mixed, origin: ?string, id: string}> platné dohody o samostatnosti firmy podle oblasti */
function demoSeedAutonomy(string $company): array
{
    $rules = CompanyContext::run($company, fn () => array_filter(app(RulesInEffect::class)->everything(), fn (RuleInEffect $rule) => $rule->kind === 'autonomy'));

    return array_column(array_map(fn (RuleInEffect $rule) => ['area' => $rule->params['topic'] ?? null, 'level' => $rule->params['level'] ?? null, 'origin' => $rule->origin?->value, 'id' => $rule->versionId], $rules), null, 'area');
}

it('doplní výchozí dohodu, kterou firma nemá, a dohodu, kterou firma v oblasti má, nepřepíše (#2023)', function () {
    $owner = Actor::tradesman($this->company, $this->user);
    // Změna dohody až po registraci: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    $this->travelTo(CarbonImmutable::parse('2026-11-09 08:16', 'UTC'));
    $before = demoSeedAutonomy($this->company);
    // Firma bez dohody o zprávách (jako firma založená před ní) a s vlastní dohodou o termínech.
    expect(app(Actions::class)->run($owner, new EndRule($before['messages']['id']))->ok())->toBeTrue()
        ->and(app(Actions::class)->run($owner, new AgreeRule('autonomy', 'company', null, '', 'sentence', ['level' => 'ask', 'area' => 'appointments'], supersedes: $before['appointments']['id']))->ok())->toBeTrue();

    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    app()->instance('env', 'testing');

    $after = array_map(fn (array $rule) => [$rule['level'], $rule['origin']], demoSeedAutonomy($this->company));
    expect($after)->toEqual(['appointments' => ['ask', 'sentence'], 'invoice_facts' => ['do_and_tell', 'default'], 'messages' => ['do_and_tell', 'default'], 'message_receipts' => ['do_and_tell', 'default'], 'quote_follow_ups' => ['do_and_tell', 'default'], 'papers' => ['ask', 'default']]);
});
