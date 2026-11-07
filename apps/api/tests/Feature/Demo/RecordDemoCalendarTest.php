<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Demo\Calendar\RecordDemoCalendar;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/* Ukázkový kalendář (#603) zapisuje jen systém a jen aktivnímu členovi firmy. */

function demoCalendarAction(string $userId): RecordDemoCalendar
{
    return new RecordDemoCalendar($userId, '2026-11-10T12:00:00+01:00', '2026-11-10T13:00:00+01:00', '2026-11-11', '2026-11-14');
}

function demoCalendarRows(Company $company): array
{
    return [CompanyActions::count($company, 'busy_times'), CompanyActions::count($company, 'absences')];
}

it('řemeslníkovi ukázkový kalendář zapsat nedovolí', function () {
    [$company] = Companies::two();
    $worker = Companies::user();
    Companies::addMember($company, $worker);

    $result = CompanyActions::run($company, demoCalendarAction($worker->id), actor: Actor::tradesman($company->id, $worker->id));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('demo_only')
        ->and(demoCalendarRows($company))->toBe([0, 0]);
});

it('uživateli cizí firmy nic nezapíše', function () {
    [$company, $foreign] = Companies::two();
    $stranger = Companies::user();
    Companies::addMember($foreign, $stranger);

    $result = CompanyActions::run($company, demoCalendarAction($stranger->id));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('member_not_active')
        ->and(demoCalendarRows($company))->toBe([0, 0])
        ->and(demoCalendarRows($foreign))->toBe([0, 0]);
});
