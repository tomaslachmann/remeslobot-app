<?php

use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Domain\Subscriptions\Plans\Plans;
use App\Domain\Subscriptions\PricePoints\PricePointDraw;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Subscriptions;
use Tests\Support\Users\SignIns;

/*
 * Předplatné firmy (#317) přes šev doménových akcí: vzniká s firmou při registraci, firma má
 * právě jedno s tarifem, cenovým bodem losem, obdobím platby a stavem.
 */

it('registrace založí firmě právě jedno předplatné: Parťák, cenový bod losem, měsíc, bez zkušebního období', function () {
    config(['subscriptions.free_pilot_identity' => hash_hmac('sha256', 'phone:'.SignIns::freshPhone(), config('app.key'))]);
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00 Europe/Prague'));
    $signIn = SignIns::phone($this, SignIns::freshPhone())->assertCreated();
    $companyId = UserContext::run($signIn->json('user_id'), fn () => DB::table('memberships')->value('company_id'));
    $company = Companies::find($companyId);

    $subscriptions = CompanyContext::run($company->id, fn () => Subscription::query()->get());
    expect($subscriptions)->toHaveCount(1);
    $subscription = $subscriptions->sole();
    expect($subscription->plan)->toBe(AssistantPlan::NAME)
        ->and($subscription->price_point)->toBeIn([39_000, 69_000, 99_000])
        ->and($subscription->currency)->toBe('CZK')
        ->and($subscription->billing_period)->toBe(MonthlyBilling::NAME)
        ->and($subscription->minutes_included)->toBe(100)
        ->and($subscription->minutes_used_month)->toBe(0)
        ->and($subscription->overage_cap)->toBe(20_000)
        ->and($subscription->minutes_month_start->toIso8601String())->toBe('2026-11-09T09:00:00+00:00')
        ->and($subscription->trial_ends_at)->toBeNull()
        ->and($subscription->version)->toBe(1)
        ->and($company->mode)->toBe(CompanyMode::Active)
        ->and($company->version)->toBe(1);
});

it('cenový bod je ten z losu a událost nese jen tarif, bod a období', function () {
    $company = Companies::create('Hájek podlahy');
    Subscriptions::drawAlways(69_000);

    $result = Subscriptions::start($company);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(Subscriptions::of($company)->price_point)->toBe(69_000)
        ->and(CompanyActions::events($company, 'subscription.'))->toBe([[
            'type' => 'subscription.started',
            'aggregate_id' => $result->data['subscription_id'],
            'payload' => ['plan' => 'assistant', 'price_point' => 69_000, 'billing_period' => 'month'],
        ]])
        ->and(CompanyActions::events($company, 'subscription.'))->toContainNoPersonalData([$company->name, $company->slug]);
});

it('zkušební období končí za kalendářní měsíc v pásmu firmy, i přes změnu času a na konci měsíce', function (string $now, string $end) {
    config([SubscriptionPayments::CONFIG => true]);
    $this->travelTo(CarbonImmutable::parse($now));
    $company = Companies::create('Hájek podlahy');

    Subscriptions::start($company);

    expect(Subscriptions::of($company)->trial_ends_at->toIso8601String())->toBe($end);
})->with([
    'přes konec letního času' => ['2026-10-20 10:00 Europe/Prague', '2026-11-20T09:00:00+00:00'],
    '31. ledna skončí posledního února' => ['2027-01-31 12:00 Europe/Prague', '2027-02-28T11:00:00+00:00'],
]);

it('druhé předplatné téže firmy odmítne a první zůstane', function () {
    $company = Companies::create('Hájek podlahy');
    $first = Subscriptions::start($company);

    $second = Subscriptions::start($company, period: YearlyBilling::NAME);

    expect($second->outcome)->toBe(Outcome::Rejected)
        ->and($second->data['code'])->toBe('subscription_exists')
        ->and(CompanyActions::count($company, 'subscriptions'))->toBe(1)
        ->and(Subscriptions::of($company)->id)->toBe($first->data['subscription_id']);
});

it('neznámý tarif nebo období odmítne a nic nezaloží', function (string $plan, string $period, string $code) {
    $company = Companies::create('Hájek podlahy');

    $result = Subscriptions::start($company, $plan, $period);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code)
        ->and(CompanyActions::count($company, 'subscriptions'))->toBe(0);
})->with([
    'tarif' => ['premium', 'month', 'unknown_plan'],
    'období' => ['assistant', 'week', 'unknown_billing_period'],
]);

it('vlastník zvolí roční platbu: verze a událost, stejná volba podruhé nic nezmění', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $id = Subscriptions::start($company)->data['subscription_id'];

    $chosen = Subscriptions::choose($company, $owner, $id, YearlyBilling::NAME, 1);
    $again = Subscriptions::choose($company, $owner, $id, YearlyBilling::NAME, 2);

    expect($chosen->outcome)->toBe(Outcome::Ok)
        ->and($chosen->data['version'])->toBe(2)
        ->and($again->data['version'])->toBe(2)
        ->and(Subscriptions::of($company)->billing_period)->toBe('year')
        // Payload je jsonb: pořadí klíčů neurčuje.
        ->and(array_column(CompanyActions::events($company, 'subscription.'), 'payload'))->toEqual([
            ['plan' => 'assistant', 'price_point' => Subscriptions::of($company)->price_point, 'billing_period' => 'month'],
            ['billing_period' => 'year', 'version' => 2],
        ]);
});

it('období platby nezmění člen bez role vlastníka, zastaralá verze ani neznámé období', function (string $role, string $period, int $version, Outcome $outcome) {
    $company = Companies::create('Hájek podlahy');
    $user = Companies::user();
    Companies::addMember($company, $user, $role);
    $id = Subscriptions::start($company)->data['subscription_id'];

    $result = Subscriptions::choose($company, $user, $id, $period, $version);

    expect($result->outcome)->toBe($outcome)
        ->and(Subscriptions::of($company)->billing_period)->toBe('month')
        ->and(Subscriptions::of($company)->version)->toBe(1);
})->with([
    'člen' => ['member', 'year', 1, Outcome::Rejected],
    'zastaralá verze' => ['owner', 'year', 7, Outcome::Conflict],
    'neznámé období' => ['owner', 'week', 1, Outcome::Rejected],
]);

it('stav firmy v databázi odpovídá výčtu v kódu a nová firma ho má i před načtením', function () {
    expect(CheckConstraints::values('companies_mode_check'))->toEqualCanonicalizing(array_column(CompanyMode::cases(), 'value'))
        ->and((new Company)->mode)->toBe(CompanyMode::Trial);
});

it('vyvážený los: devět firem dostane tři cenové body po třech', function () {
    $companies = array_map(fn (int $i) => Companies::create("Firma {$i}"), range(1, 9));

    foreach ($companies as $company) {
        Subscriptions::start($company);
    }

    $points = array_map(fn ($company) => Subscriptions::of($company)->price_point, $companies);

    expect(array_count_values($points))->toEqualCanonicalizing([39_000 => 3, 69_000 => 3, 99_000 => 3]);
});

it('vyvážený los dá nové firmě nejméně obsazený bod', function () {
    Subscriptions::drawAlways(39_000);
    Subscriptions::start(Companies::create('Firma 1'));
    Subscriptions::drawAlways(69_000);
    Subscriptions::start(Companies::create('Firma 2'));
    app()->forgetInstance(PricePointDraw::class);
    $company = Companies::create('Hájek podlahy');

    Subscriptions::start($company);

    expect(Subscriptions::of($company)->price_point)->toBe(99_000);
});

it('mezi stejně obsazenými body rozhodne náhoda, ne pořadí bodů', function () {
    $plan = app(Plans::class)->get(AssistantPlan::NAME);
    $draws = array_map(function (int $seed) use ($plan) {
        app()->instance(Randomizer::class, new Randomizer(new Mt19937($seed)));

        return DB::transaction(fn () => app(PricePointDraw::class)->draw($plan));
    }, range(1, 20));

    expect(array_values(array_unique($draws)))->toEqualCanonicalizing($plan->pricePoints());
});

it('databáze drží nejvýš jedno předplatné na firmu', function () {
    $company = Companies::create('Hájek podlahy');
    CompanyActions::run($company, new InsertRow('subscriptions', Subscriptions::row($company->id)));

    expect(fn () => CompanyActions::run($company, new InsertRow('subscriptions', Subscriptions::row($company->id))))->toThrow(QueryException::class);
});

it('databáze odmítne záporné minuty a strop, nulovou cenu, jinou měnu a jméno modulu mimo tvar', function (array $override) {
    $company = Companies::create('Hájek podlahy');

    expect(fn () => CompanyActions::run($company, new InsertRow('subscriptions', Subscriptions::row($company->id, $override))))->toThrow(QueryException::class);
})->with([
    'záporné minuty v ceně' => [['minutes_included' => -1]],
    'záporné minuty měsíce' => [['minutes_used_month' => -1]],
    'záporný strop doplatku' => [['overage_cap' => -1]],
    'nulová cena' => [['price_point' => 0]],
    'jiná měna' => [['currency' => 'EUR']],
    'tarif mimo tvar jména' => [['plan' => 'Parťák']],
    'období mimo tvar jména' => [['billing_period' => 'Month']],
]);

it('bezplatný pilot přes ověřenou identitu nemá bod ani podíl na losu', function () {
    $this->mock(PricePointDraw::class)->shouldNotReceive('draw');
    $phone = SignIns::freshPhone();
    config(['subscriptions.free_pilot_identity' => hash_hmac('sha256', "phone:{$phone}", config('app.key'))]);
    $signIn = SignIns::phone($this, $phone)->assertCreated();
    $companyId = UserContext::run($signIn->json('user_id'), fn () => DB::table('memberships')->value('company_id'));
    $company = Companies::find($companyId);

    expect(Subscriptions::of($company))->price_point->toBeNull()->trial_ends_at->toBeNull()->minutes_included->toBe(100)
        ->and($company->mode)->toBe(CompanyMode::Active)
        ->and(DB::select('select * from subscription_price_point_counts(?)', [AssistantPlan::NAME]))->toBe([])
        ->and(CompanyActions::events($company, 'subscription.'))->toContainNoPersonalData([$phone]);
});

it('po pilotu registrace nelosuje a začíná zkouškou bez vymyšlené ceny', function () {
    config([SubscriptionPayments::CONFIG => true]);
    $this->mock(PricePointDraw::class)->shouldNotReceive('draw');
    $signIn = SignIns::phone($this, SignIns::freshPhone())->assertCreated();
    $companyId = UserContext::run($signIn->json('user_id'), fn () => DB::table('memberships')->value('company_id'));
    $company = Companies::find($companyId);

    expect(Subscriptions::of($company))->price_point->toBeNull()->trial_ends_at->not->toBeNull()->minutes_included->toBe(30)
        ->and($company->mode)->toBe(CompanyMode::Trial);
});

it('v pilotu neprošlá platba ani konec zkoušky nezmění stav, verzi ani události', function (string $reason) {
    $company = Companies::create('Pilot');
    Subscriptions::start($company);
    $before = Companies::find($company->id);

    $result = CompanyActions::run($company, SwitchReducedMode::enter($reason));
    expect($result->data)->toMatchArray(['switched' => false, 'mode' => 'active', 'reason' => null, 'version' => $before->version])
        ->and(CompanyActions::events($company, 'company.reduced_mode_switched'))->toBe([]);
})->with([PaymentFailedReason::NAME, TrialEndReason::NAME]);
