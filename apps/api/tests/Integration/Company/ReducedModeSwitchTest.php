<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\AccountDeletion\AccountDeletionReason;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Subscriptions;

/*
 * Jediný přepínač úsporného režimu (#1118): `companies.mode = reduced` právě s důvodem, vstup uloží
 * stav před ním a výstup ho vrátí. Šev 1: akce přes `Actions::run`, stav firmy a události.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    $this->company = Companies::create('Hájek podlahy');
});

function reducedState(Company $company): array
{
    $fresh = Companies::find($company->id);

    return [$fresh->mode, $fresh->mode_reason, $fresh->previous_mode, $fresh->mode_reason_at?->toIso8601String()];
}

function switchEvents(Company $company): array
{
    return array_column(CompanyActions::events($company, 'company.reduced_mode_switched'), 'payload');
}

function activeCompany(Company $company): void
{
    DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update(['mode' => CompanyMode::Active->value]);
}

it('registr má právě čtyři důvody a sám se vrací jen tvrdý strop', function () {
    $reasons = app(ReducedModeReasons::class);

    expect($reasons->names())->toEqualCanonicalizing(['trial_end', 'hard_cap', 'payment_failed', 'account_deletion'])
        ->and($reasons->fromSpending())->toBe(['hard_cap']);
});

it('vstup uloží stav před úsporným režimem a výstup ho vrátí; každá změna je událost s verzí', function (CompanyMode $before) {
    if ($before === CompanyMode::Active) {
        activeCompany($this->company);
    }

    $entered = CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    expect($entered->data)->toMatchArray(['switched' => true, 'mode' => 'reduced', 'reason' => 'hard_cap', 'version' => 2])
        ->and(reducedState($this->company))->toBe([CompanyMode::Reduced, 'hard_cap', $before, '2026-11-20T09:00:00+00:00']);

    $left = CompanyActions::run($this->company, SwitchReducedMode::leave(HardCapReason::NAME));
    expect($left->data)->toMatchArray(['switched' => true, 'mode' => $before->value, 'reason' => null, 'version' => 3])
        ->and(reducedState($this->company))->toBe([$before, null, null, null])
        ->and(switchEvents($this->company))->toBe([
            ['mode' => 'reduced', 'reason' => 'hard_cap', 'version' => 2],
            ['mode' => $before->value, 'reason' => null, 'version' => 3],
        ]);
})->with([
    'ze zkušebního období' => [CompanyMode::Trial],
    'z předplatného' => [CompanyMode::Active],
]);

it('tvrdý strop jiný důvod nepřepíše; konec zkušebního období přepíše tvrdý strop a stav před ním zůstane', function () {
    activeCompany($this->company);
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));

    expect(CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME))->data['switched'])->toBeFalse()
        ->and(reducedState($this->company)[1])->toBe('trial_end');

    CompanyActions::run($this->company, SwitchReducedMode::leave(TrialEndReason::NAME));
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    $this->travel(2)->days();
    $replaced = CompanyActions::run($this->company, SwitchReducedMode::enter(PaymentFailedReason::NAME));

    expect($replaced->data['switched'])->toBeTrue()
        ->and(reducedState($this->company))->toBe([CompanyMode::Reduced, 'payment_failed', CompanyMode::Active, '2026-11-22T09:00:00+00:00'])
        ->and(array_column(switchEvents($this->company), 'reason'))->toBe(['trial_end', null, 'hard_cap', 'payment_failed']);
});

it('důvody platí naráz a režim skončí, až nezbude žádný; důvod za ukazovaným se mění bez události', function () {
    activeCompany($this->company);
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));
    $this->travel(1)->days();
    CompanyActions::run($this->company, SwitchReducedMode::enter(PaymentFailedReason::NAME));

    $again = CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));
    expect($again->data)->toMatchArray(['switched' => false, 'reason' => 'payment_failed', 'version' => 3]);

    $left = CompanyActions::run($this->company, SwitchReducedMode::leave(PaymentFailedReason::NAME));
    expect($left->data)->toMatchArray(['switched' => true, 'mode' => 'reduced', 'reason' => 'trial_end'])
        ->and(reducedState($this->company))->toBe([CompanyMode::Reduced, 'trial_end', CompanyMode::Active, '2026-11-20T09:00:00+00:00']);

    CompanyActions::run($this->company, SwitchReducedMode::enter(PaymentFailedReason::NAME));
    expect(CompanyActions::run($this->company, SwitchReducedMode::leave(TrialEndReason::NAME))->data)->toMatchArray(['switched' => false, 'reason' => 'payment_failed', 'version' => 6])
        ->and(CompanyActions::run($this->company, SwitchReducedMode::leave(PaymentFailedReason::NAME))->data['mode'])->toBe('active')
        ->and(array_column(switchEvents($this->company), 'reason'))->toBe(['trial_end', 'payment_failed', 'trial_end', 'payment_failed', null]);
});

it('zaplacení udělá ze zkušební firmy platící, až skončí i druhý důvod, v kterémkoli pořadí', function (string $first, string $second) {
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter($first));
    CompanyActions::run($this->company, SwitchReducedMode::enter($second));
    CompanyActions::run($this->company, SwitchReducedMode::leave(PaymentFailedReason::NAME, to: CompanyMode::Active));
    CompanyActions::run($this->company, SwitchReducedMode::leave(AccountDeletionReason::NAME));

    expect(reducedState($this->company))->toBe([CompanyMode::Active, null, null, null]);
})->with([
    'platba za ukazovaným' => [PaymentFailedReason::NAME, AccountDeletionReason::NAME],
    'platba ukazovaná' => [AccountDeletionReason::NAME, PaymentFailedReason::NAME],
]);

it('tvrdý strop se vedle jiného důvodu nedrží', function () {
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    CompanyActions::run($this->company, SwitchReducedMode::enter(PaymentFailedReason::NAME));
    CompanyActions::run($this->company, SwitchReducedMode::leave(PaymentFailedReason::NAME, to: CompanyMode::Active));

    expect(reducedState($this->company))->toBe([CompanyMode::Active, null, null, null]);
});

it('po odchodu ukazovaného důvodu se ukáže nejnovější ze zbylých', function () {
    Subscriptions::payments();
    foreach ([TrialEndReason::NAME, PaymentFailedReason::NAME, AccountDeletionReason::NAME] as $reason) {
        CompanyActions::run($this->company, SwitchReducedMode::enter($reason));
        $this->travel(1)->days();
    }
    CompanyActions::run($this->company, SwitchReducedMode::leave(AccountDeletionReason::NAME));

    expect(reducedState($this->company))->toBe([CompanyMode::Reduced, 'payment_failed', CompanyMode::Trial, '2026-11-21T09:00:00+00:00']);
});

it('opakovaný vstup se stejným důvodem a výstup s jiným důvodem nebo jiným okamžikem nic nezmění', function () {
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    $since = Companies::find($this->company->id)->mode_reason_at;

    $unchanged = [
        CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME)),
        CompanyActions::run($this->company, SwitchReducedMode::leave(TrialEndReason::NAME)),
        CompanyActions::run($this->company, SwitchReducedMode::leave(HardCapReason::NAME, $since?->subSecond())),
    ];

    expect(array_map(fn ($result) => $result->data['switched'], $unchanged))->toBe([false, false, false])
        ->and(reducedState($this->company)[1])->toBe('hard_cap')
        ->and(switchEvents($this->company))->toHaveCount(1)
        ->and(CompanyActions::run($this->company, SwitchReducedMode::leave(HardCapReason::NAME, $since))->data['switched'])->toBeTrue();
});

it('opakovaný vstup s trvalým důvodem nezmění okamžik ani nevyrobí událost', function () {
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));
    $this->travel(1)->days();

    expect(CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME))->data['switched'])->toBeFalse()
        ->and(reducedState($this->company)[3])->toBe('2026-11-20T09:00:00+00:00')
        ->and(switchEvents($this->company))->toHaveCount(1);
});

it('nový důvod u firmy ze zkušebního období ponechá uložené zkušební období', function () {
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));

    expect(reducedState($this->company)[2])->toBe(CompanyMode::Trial);
});

it('výstup firmy mimo úsporný režim nic nezmění', function () {
    expect(CompanyActions::run($this->company, SwitchReducedMode::leave(HardCapReason::NAME))->data)
        ->toMatchArray(['switched' => false, 'mode' => 'trial', 'reason' => null])
        ->and(switchEvents($this->company))->toBe([]);
});

it('neznámý důvod akce odmítne', function () {
    $result = CompanyActions::run($this->company, SwitchReducedMode::enter('vacation'));

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe('unknown_reduced_mode_reason')
        ->and(reducedState($this->company)[0])->toBe(CompanyMode::Trial);
});

it('parťák bez uživatele ani zákazník přes odkaz úsporný režim nepřepnou', function (Closure $actor) {
    Subscriptions::payments();
    $result = CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME), actor: $actor($this->company));

    expect($result->ok())->toBeFalse()
        ->and(reducedState($this->company)[0])->toBe(CompanyMode::Trial);
})->with([
    'parťák' => [fn (Company $company) => Actor::assistant($company->id)],
    'zákazník přes odkaz' => [fn (Company $company) => Actor::customerLink($company->id, (string) Str::uuid7())],
]);

it('databáze drží úsporný režim právě s důvodem, stavem před ním a okamžikem', function (array $columns) {
    $owner = DB::connection(Connections::OWNER);

    expect(fn () => $owner->table('companies')->where('id', $this->company->id)->update($columns))->toThrow(QueryException::class, 'companies_');
})->with([
    'úsporný bez důvodu' => [['mode' => 'reduced']],
    'důvod mimo úsporný režim' => [['mode_reason' => 'hard_cap', 'previous_mode' => 'trial', 'mode_reason_at' => '2026-11-20 09:00Z']],
    'bez stavu před ním' => [['mode' => 'reduced', 'mode_reason' => 'hard_cap', 'mode_reason_at' => '2026-11-20 09:00Z']],
    'bez okamžiku' => [['mode' => 'reduced', 'mode_reason' => 'hard_cap', 'previous_mode' => 'trial']],
    'stav před ním úsporný' => [['mode' => 'reduced', 'mode_reason' => 'hard_cap', 'previous_mode' => 'reduced', 'mode_reason_at' => '2026-11-20 09:00Z']],
    'důvod mimo tvar jména' => [['mode' => 'reduced', 'mode_reason' => 'Hard Cap', 'previous_mode' => 'trial', 'mode_reason_at' => '2026-11-20 09:00Z']],
]);

it('po vypnutí plateb lze výslovně opustit dřívější úsporný režim předplatného', function (string $reason) {
    activeCompany($this->company);
    Subscriptions::payments();
    expect(CompanyActions::run($this->company, SwitchReducedMode::enter($reason))->data['switched'])->toBeTrue();

    Subscriptions::payments(false);
    $left = CompanyActions::run($this->company, SwitchReducedMode::leave($reason));

    expect($left->data['switched'])->toBeTrue()
        ->and(reducedState($this->company))->toBe([CompanyMode::Active, null, null, null])
        ->and(array_column(switchEvents($this->company), 'reason'))->toBe([$reason, null]);
})->with([PaymentFailedReason::NAME, TrialEndReason::NAME]);
