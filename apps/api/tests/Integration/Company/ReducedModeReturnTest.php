<?php

use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Subscriptions;

/*
 * Návrat z úsporného režimu po tvrdém stropu (#1118, rozhodnutí zakladatele 16. 11. 2026: „Sama se
 * vrátí“): začátkem dalšího kalendářního měsíce v pásmu firmy do stavu před stropem. Konec
 * zkušebního období a neprošlá platba se samy nevracejí.
 */

uses(CleanDatabase::class);

function reducedCompany(string $name, string $reason, string $timezone = 'Europe/Prague', CompanyMode $before = CompanyMode::Trial): Company
{
    $company = Companies::create($name);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update(['timezone' => $timezone, 'mode' => $before->value]);
    CompanyActions::run($company, SwitchReducedMode::enter($reason));

    return Companies::find($company->id);
}

function returnAt(string $instant): void
{
    test()->travelTo(CarbonImmutable::parse($instant));
    test()->artisan('companies:reduced-mode-return')->assertSuccessful();
}

it('firma po tvrdém stropu se vrátí až začátkem dalšího měsíce ve svém pásmu, do stavu před stropem', function () {
    // V Aucklandu začíná prosinec 30. 11. v 11:00 UTC, v Praze až v 23:00 UTC.
    test()->travelTo(CarbonImmutable::parse('2026-11-20 10:00Z'));
    $auckland = reducedCompany('Hájek podlahy', HardCapReason::NAME, 'Pacific/Auckland', CompanyMode::Active);
    $prague = reducedCompany('Novák instalace', HardCapReason::NAME);

    returnAt('2026-11-30 10:59Z');
    expect(Companies::find($auckland->id)->mode)->toBe(CompanyMode::Reduced);

    returnAt('2026-11-30 11:00Z');
    expect(Companies::find($auckland->id)->mode)->toBe(CompanyMode::Active)
        ->and(Companies::find($prague->id)->mode)->toBe(CompanyMode::Reduced);

    returnAt('2026-11-30 23:00Z');
    $returned = Companies::find($prague->id);
    expect($returned->mode)->toBe(CompanyMode::Trial)
        ->and($returned->mode_reason)->toBeNull()
        ->and(array_column(CompanyActions::events($returned, 'company.reduced_mode_switched'), 'payload'))->toBe([
            ['mode' => 'reduced', 'reason' => 'hard_cap', 'version' => 2],
            ['mode' => 'trial', 'reason' => null, 'version' => 3],
        ]);
});

it('konec zkušebního období a neprošlá platba se samy nevracejí ani po měsících', function (string $reason) {
    test()->travelTo(CarbonImmutable::parse('2026-11-20 10:00Z'));
    Subscriptions::payments();
    $company = reducedCompany('Hájek podlahy', $reason);

    returnAt('2027-02-01 12:00Z');

    expect(Companies::find($company->id)->mode_reason)->toBe($reason);
})->with([TrialEndReason::NAME, PaymentFailedReason::NAME]);

it('firma, které konec zkušebního období přepsal tvrdý strop, se začátkem měsíce nevrátí', function () {
    test()->travelTo(CarbonImmutable::parse('2026-11-20 10:00Z'));
    $company = reducedCompany('Hájek podlahy', HardCapReason::NAME);
    Subscriptions::payments();
    CompanyActions::run($company, SwitchReducedMode::enter(TrialEndReason::NAME));

    returnAt('2026-12-01 12:00Z');

    expect(Companies::find($company->id))->mode->toBe(CompanyMode::Reduced)->mode_reason->toBe('trial_end');
});

it('druhý běh v novém měsíci nic nezdvojí', function () {
    test()->travelTo(CarbonImmutable::parse('2026-11-20 10:00Z'));
    $company = reducedCompany('Hájek podlahy', HardCapReason::NAME);

    returnAt('2026-12-01 12:00Z');
    returnAt('2026-12-01 13:00Z');

    expect(CompanyActions::events($company, 'company.reduced_mode_switched'))->toHaveCount(2);
});

it('návrat nese okamžik důvodu, takže mezitím změněný důvod nepřepíše', function () {
    test()->travelTo(CarbonImmutable::parse('2026-11-20 10:00Z'));
    $company = reducedCompany('Hájek podlahy', HardCapReason::NAME);

    returnAt('2026-12-01 12:00Z');

    $input = json_decode((string) DB::connection(Connections::OWNER)->table('action_invocations')
        ->where('company_id', $company->id)->where('idempotency_key', 'like', 'reduced-mode-return:%')->value('input'), true);
    expect($input)->toMatchArray(['reason' => 'hard_cap', 'entering' => false, 'reasonSince' => '2026-11-20T10:00:00.000000Z']);
});

it('plánovač pouští návrat každou hodinu na jednom serveru', function () {
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (Event $event) => str_contains((string) $event->command, 'companies:reduced-mode-return'),
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->onOneServer)->toBeTrue();
});
