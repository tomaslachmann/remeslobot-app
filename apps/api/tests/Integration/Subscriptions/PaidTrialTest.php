<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\EndPaidTrial;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\AccountDeletion\AccountDeletionReason;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Subscriptions\Actions\RecordFailedPayment;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Overview\AccountOverview;
use App\Domain\Subscriptions\Overview\AccountSnapshot;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Subscriptions;

/*
 * Firma, která zaplatila už ve zkušebním období (#2496, šev 1): po jeho konci ji hodinový příkaz vede jako platící.
 * Zakladatel 27. 12. 2026: „Ano, samostatný tiket (Recommended)“. Úsporný režim ani zprávy řemeslníkovi se nemění.
 * Firma začíná 25. 10. 2026 v 10:30, zkušební období jí končí 25. 11. 2026 v 10:30.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Subscriptions::payments();
    paidTrialAt('2026-10-25 10:30');
    $this->company = Companies::create('Hájek podlahy');
    $this->subscriptionId = Subscriptions::start($this->company)->data['subscription_id'];
    Companies::addMember($this->company, Companies::user());
});

function paidTrialAt(string $local): void
{
    test()->travelTo(CarbonImmutable::parse($local, 'Europe/Prague'));
}

/** Běh hodinového příkazu v daný místní čas. */
function paidTrialRun(string $local): void
{
    paidTrialAt($local);
    test()->artisan('companies:trial-end')->assertSuccessful();
}

/** Přijatá měsíční platba v daný místní čas. */
function paidTrialPay(string $local, ?Company $company = null): void
{
    paidTrialAt($local);
    $company ??= test()->company;
    $payment = new RecordPeriodPayment(Subscriptions::of($company)->id, FakeGateway::NAME, MonthlyBilling::NAME, 60_379, 'CZK', now()->toIso8601String());
    expect(CompanyActions::run($company, $payment)->ok())->toBeTrue();
}

function paidTrialFail(string $local): void
{
    paidTrialAt($local);
    expect(CompanyActions::run(test()->company, new RecordFailedPayment(test()->subscriptionId, FakeGateway::NAME, now()->toIso8601String()))->data['recorded'])->toBeTrue();
}

/** @return array{CompanyMode, string|null} */
function paidTrialMode(?Company $company = null): array
{
    $fresh = Companies::find(($company ?? test()->company)->id);

    return [$fresh->mode, $fresh->mode_reason];
}

function paidTrialAccount(): AccountSnapshot
{
    return CompanyContext::run(test()->company->id, fn () => app(AccountOverview::class)->of(Company::current()));
}

function paidTrialEnds(): int
{
    return count(CompanyActions::events(test()->company, 'company.paid_trial_ended'));
}

function paidTrialEntries(): int
{
    return CompanyActions::count(test()->company, 'conversation_entries');
}

it('zaplacená firma je přesně koncem zkušebního období platící, jednou a beze slova, a Účet zkušební období neukazuje', function () {
    paidTrialPay('2026-11-20 09:00');
    paidTrialRun('2026-11-25 10:29:59');
    expect(paidTrialMode())->toBe([CompanyMode::Trial, null])
        ->and(paidTrialAccount()->payment->trialEndsAt)->not->toBeNull();

    $version = Companies::find($this->company->id)->version + 1;
    paidTrialRun('2026-11-25 10:30');
    paidTrialRun('2026-11-25 11:30');

    expect(paidTrialMode())->toBe([CompanyMode::Active, null])
        ->and(paidTrialAccount())->mode->toBe(CompanyMode::Active)->payment->trialEndsAt->toBeNull()
        ->and(array_column(CompanyActions::events($this->company, 'company.paid_trial_ended'), 'payload'))->toBe([['version' => $version]])
        ->and(Companies::find($this->company->id)->version)->toBe($version)
        ->and(CompanyActions::events($this->company, 'company.reduced_mode_switched'))->toBe([])
        ->and(paidTrialEntries())->toBe(0);
});

it('zaplacená firma zůstane platící, i když jí zaplacené období skončí bez další platby', function () {
    paidTrialPay('2026-11-20 09:00');
    paidTrialRun('2026-11-25 11:00');
    paidTrialRun('2027-02-01 09:00');

    expect(paidTrialMode())->toBe([CompanyMode::Active, null])
        ->and(paidTrialEntries())->toBe(0);
});

it('platící je i firma, které zaplacené období skončilo dřív, než příkaz běžel', function () {
    paidTrialPay('2026-10-25 10:40');
    paidTrialRun('2027-02-01 09:00');

    expect(paidTrialMode())->toBe([CompanyMode::Active, null]);
});

it('úsporný režim příkaz nechá být a firmu převede, až ji pustí', function () {
    paidTrialPay('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    paidTrialRun('2026-11-25 11:00');
    expect(CompanyActions::run($this->company, new EndPaidTrial($this->subscriptionId))->data['activated'])->toBeFalse()
        ->and(paidTrialMode())->toBe([CompanyMode::Reduced, 'hard_cap'])
        ->and(paidTrialAccount()->payment->trialEndsAt)->toBeNull();

    paidTrialAt('2026-12-01 00:00');
    $this->artisan('companies:reduced-mode-return')->assertSuccessful();
    paidTrialRun('2026-12-01 00:00');
    expect(paidTrialMode())->toBe([CompanyMode::Active, null])
        ->and(paidTrialEnds())->toBe(1)
        ->and(paidTrialEntries())->toBe(0);
});

it('účet ke smazání drží zaplacenou firmu v úsporném režimu a po obnovení je platící', function () {
    paidTrialPay('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    paidTrialRun('2026-11-25 11:00');
    expect(paidTrialMode())->toBe([CompanyMode::Reduced, 'account_deletion']);

    CompanyActions::run($this->company, SwitchReducedMode::leave(AccountDeletionReason::NAME));
    paidTrialRun('2026-11-25 12:00');
    expect(paidTrialMode())->toBe([CompanyMode::Active, null]);
});

it('firma, která zaplatila až po konci a zůstala ve zkušebním období, je platící taky', function (Closure $before) {
    $before();
    expect(paidTrialMode())->toBe([CompanyMode::Trial, null]);
    paidTrialPay('2026-11-27 09:00');
    paidTrialRun('2026-11-27 10:00');

    expect(paidTrialMode())->toBe([CompanyMode::Active, null]);
})->with([
    'platba před během příkazu' => [fn () => null],
    'platba během lhůt neprošlé platby' => [function () {
        paidTrialFail('2026-11-24 09:00');
        paidTrialRun('2026-11-25 11:00');
    }],
    'ruční návrat provozovatelem' => [function () {
        paidTrialRun('2026-11-25 11:00');
        CompanyActions::run(test()->company, SwitchReducedMode::leave(TrialEndReason::NAME));
    }],
]);

it('neprošlá další platba zaplacené firmy převodu nebrání a její lhůty běží dál', function () {
    paidTrialPay('2026-10-25 10:40');
    paidTrialFail('2026-11-25 10:45');
    paidTrialRun('2026-11-25 11:00');
    $this->artisan('subscriptions:unpaid')->assertSuccessful();
    expect(paidTrialMode())->toBe([CompanyMode::Active, null]);

    paidTrialAt('2026-12-09 11:00');
    $this->artisan('subscriptions:unpaid')->assertSuccessful();
    expect(paidTrialMode())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(Companies::find($this->company->id)->previous_mode)->toBe(CompanyMode::Active);
});

it('firmu bez platby příkaz mezi platící nepřevede', function () {
    paidTrialFail('2026-11-24 09:00');
    paidTrialRun('2026-11-25 11:00');

    expect(paidTrialMode())->toBe([CompanyMode::Trial, null])
        ->and(CompanyActions::run($this->company, new EndPaidTrial($this->subscriptionId))->data['activated'])->toBeFalse();
});

it('s vypnutými platbami se nic nezmění', function () {
    paidTrialPay('2026-11-20 09:00');
    Subscriptions::payments(false);
    paidTrialRun('2026-11-25 11:00');

    expect(paidTrialMode())->toBe([CompanyMode::Trial, null]);
});

it('převod ověří konec znovu pod zámkem a nezapíše ho řemeslník', function () {
    paidTrialPay('2026-11-20 09:00');
    paidTrialAt('2026-11-25 10:29:59');
    expect(CompanyActions::run($this->company, new EndPaidTrial($this->subscriptionId))->data['activated'])->toBeFalse();

    paidTrialAt('2026-11-25 10:30');
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    expect(CompanyActions::run($this->company, new EndPaidTrial($this->subscriptionId), actor: Actor::tradesman($this->company->id, $user->id))->rejectionCode(''))->toBe('system_required')
        ->and(paidTrialMode())->toBe([CompanyMode::Trial, null]);
});

it('převede všechny zaplacené firmy po dávkách, selhání jedné další nezastaví a cizí předplatné je 404', function () {
    $others = [Companies::create('Novák elektro'), Companies::create('Malý malíř')];
    array_walk($others, fn (Company $company) => Subscriptions::start($company));
    paidTrialPay('2026-11-20 09:00');
    array_walk($others, fn (Company $company) => paidTrialPay('2026-11-20 09:00', $company));
    $batches = 0;
    DB::listen(function (QueryExecuted $query) use (&$batches): void {
        if (str_contains($query->sql, 'paid_trial_companies') && ++$batches > 10) {
            throw new RuntimeException('Dávky se opakují pořád dokola.');
        }
    });
    paidTrialAt('2026-11-25 11:00');
    $owner = DB::connection(Connections::OWNER);
    $owner->unprepared("create function test_break_paid_trial() returns trigger language plpgsql as $$ begin raise exception 'test'; end $$;
        create trigger test_break_paid_trial before update on companies for each row when (old.id = '{$this->company->id}') execute function test_break_paid_trial();");
    try {
        $this->artisan('companies:trial-end', ['--limit' => 1])->assertFailed();
    } finally {
        $owner->unprepared('drop trigger test_break_paid_trial on companies; drop function test_break_paid_trial();');
    }

    expect(paidTrialMode())->toBe([CompanyMode::Trial, null])
        ->and(paidTrialMode($others[0]))->toBe([CompanyMode::Active, null])
        ->and(paidTrialMode($others[1]))->toBe([CompanyMode::Active, null])
        ->and($batches)->toBe(4)
        ->and(fn () => CompanyActions::run($others[0], new EndPaidTrial($this->subscriptionId)))->toThrow(ModelNotFoundException::class);

    paidTrialRun('2026-11-25 12:00');
    expect(paidTrialMode())->toBe([CompanyMode::Active, null]);
});

it('firmu, která do úsporného režimu přešla těsně po výběru, převede až další běh po něm', function () {
    paidTrialPay('2026-11-20 09:00');
    $entered = false;
    DB::listen(function (QueryExecuted $query) use (&$entered): void {
        if (! $entered && str_contains($query->sql, 'paid_trial_companies')) {
            $entered = true;
            CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
        }
    });
    paidTrialRun('2026-11-25 11:00');
    expect(paidTrialMode())->toBe([CompanyMode::Reduced, 'hard_cap']);

    CompanyActions::run($this->company, SwitchReducedMode::leave(HardCapReason::NAME));
    paidTrialRun('2026-11-25 12:00');
    expect(paidTrialMode())->toBe([CompanyMode::Active, null]);
});

it('příkaz prochází jen zaplacené firmy vedené ve zkušebním období', function () {
    $candidates = fn (): int => count(DB::select('select company_id from paid_trial_companies(now() + interval \'10 years\', null, 500)'));
    expect($candidates())->toBe(0);

    paidTrialPay('2026-11-20 09:00');
    expect($candidates())->toBe(1);
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    expect($candidates())->toBe(0);
    CompanyActions::run($this->company, SwitchReducedMode::leave(HardCapReason::NAME));

    paidTrialRun('2026-11-25 11:00');
    expect($candidates())->toBe(0);
});

it('převod, který čeká na souběžný vstup do úsporného režimu, ho nezruší', function () {
    paidTrialPay('2026-11-20 09:00');
    // Proces má skutečný čas: konec zkušebního období posunutý tak, aby v něm už uplynul.
    test()->travelBack();
    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['trial_ends_at' => now()->subDay()]);
    $end = <<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'paid_trial_test'"); config(['subscriptions.payments_enabled' => true, 'subscriptions.monthly_price' => 49900]);
        echo json_encode($app->make(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Company\Actions\EndPaidTrial($argv[2]))->data['activated']);
        PHP;

    $process = CompanyContext::run($this->company->id, function () use ($end) {
        CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
        $process = AppProcess::start($end, [$this->company->id, $this->subscriptionId]);
        AppProcess::waitUntilBlocked('paid_trial_test', 1, [$process], seconds: 30);

        return $process;
    });
    $process->wait();

    expect(trim($process->getOutput()))->toBe('false', AppProcess::output($process))
        ->and(paidTrialMode())->toBe([CompanyMode::Reduced, 'hard_cap']);
});
