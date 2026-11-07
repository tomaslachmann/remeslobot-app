<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Calendar\Absence;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Tests\Support\Calendar\MemberCalendarRows;
use Tests\Support\Companies;

/*
 * Databázové zdroje obsazeno (`busy_times`) a nepřítomnost (`absences`) přes šev kalendáře
 * (#603): v aplikaci jsou napojené, čtou jen firmu z kontextu a pracují ve dnech firmy
 * (Europe/Prague). 2. 11. 2026 je pondělí, pracovní doba Po–Pá 8–16.
 */

/** Firma s pracovní dobou Po–Pá 8–16 a jejím členem; vrací ID členství. */
function storedCalendarMember(Company $company, string $userId): string
{
    $hours = [['08:00', '16:00']];
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], 60, null));

    return CompanyContext::run($company->id, fn () => Membership::activeFor($userId)?->id ?? throw new LogicException('Chybí členství.'));
}

function storedCalendarRange(string $from, string $to): TimeRange
{
    return new TimeRange(CarbonImmutable::parse($from, 'Europe/Prague'), CarbonImmutable::parse($to, 'Europe/Prague'));
}

function storedCalendarSnapshot(Company $company, string $userId, TimeRange $range): CalendarSnapshot
{
    $snapshot = CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($userId, $range));

    return $snapshot instanceof CalendarSnapshot ? $snapshot : throw new LogicException('Kalendář není nastavený.');
}

/** @return list<string> volná okna jako místní „od–do“ */
function storedCalendarWindows(Company $company, string $userId, TimeRange $range): array
{
    $local = fn (CarbonImmutable $at) => $at->setTimezone('Europe/Prague')->format('Y-m-d H:i');

    return array_map(fn (TimeRange $window) => $local($window->start).'–'.$local($window->end),
        CompanyContext::run($company->id, fn () => app(Availability::class)->slots(storedCalendarSnapshot($company, $userId, $range), $range)));
}

/** @return list<string> nepřítomnosti jako „první den–den návratu“ s příznakem aktivní */
function storedCalendarAbsences(CalendarSnapshot $snapshot): array
{
    return array_map(fn (Absence $absence) => "{$absence->firstDay}–{$absence->returnDate}".($absence->active ? '' : ' ukončená'), $snapshot->absences);
}

it('v aplikaci jsou zdroje napojené: kalendář je připojený a s prázdnými tabulkami je celá pracovní doba volná', function () {
    [$company] = Companies::two();
    $worker = Companies::user();
    Companies::addMember($company, $worker);
    storedCalendarMember($company, $worker->id);
    $range = storedCalendarRange('2026-11-02 00:00', '2026-11-03 00:00');

    $known = CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->known($worker->id, $range));

    expect(app(CompanyCalendar::class)->connected())->toBeTrue()
        ->and($known->unknown)->toBe([])
        ->and(storedCalendarWindows($company, $worker->id, $range))->toBe(['2026-11-02 08:00–2026-11-02 16:00']);
});

it('obsazení a nepřítomnost z databáze ubírají volno člena', function () {
    [$company] = Companies::two();
    $worker = Companies::user();
    $membership = Companies::addMember($company, $worker);
    storedCalendarMember($company, $worker->id);
    MemberCalendarRows::insert($company, $membership, 'busy_times', ['source' => 'said', 'during' => '[2026-11-02 09:00+01,2026-11-02 10:00+01)']);
    MemberCalendarRows::insert($company, $membership, 'absences', ['state' => 'active', 'during' => '[2026-11-03,2026-11-05)']);

    expect(storedCalendarWindows($company, $worker->id, storedCalendarRange('2026-11-02 00:00', '2026-11-06 00:00')))->toBe([
        '2026-11-02 08:00–2026-11-02 09:00',
        '2026-11-02 10:00–2026-11-02 16:00',
        '2026-11-05 08:00–2026-11-05 16:00',
    ]);
});

it('zdroje vidí jen data firmy z kontextu, ani s ID členství cizí firmy nic nedostanou', function () {
    [$first, $second] = Companies::two();
    $user = Companies::memberOfBoth($first, $second);
    storedCalendarMember($first, $user->id);
    $foreign = storedCalendarMember($second, $user->id);
    MemberCalendarRows::insert($second, $foreign, 'busy_times', ['source' => 'said', 'during' => '[2026-11-02 09:00+01,2026-11-02 10:00+01)']);
    MemberCalendarRows::insert($second, $foreign, 'absences', ['state' => 'active', 'during' => '[2026-11-03,2026-11-05)']);
    $range = storedCalendarRange('2026-11-02 00:00', '2026-11-06 00:00');

    $own = storedCalendarSnapshot($first, $user->id, $range);
    $theirs = storedCalendarSnapshot($second, $user->id, $range);
    $direct = CompanyContext::run($first->id, fn () => [
        app(BusyTimeSource::class)->forMembership($foreign, $range),
        app(AbsenceSource::class)->forMembership($foreign, $range),
    ]);

    expect($own->busyTimes)->toBe([])->and($own->absences)->toBe([])
        ->and($direct)->toBe([[], []])
        ->and($theirs->busyTimes)->toHaveCount(1)
        ->and(storedCalendarAbsences($theirs))->toBe(['2026-11-03–2026-11-05']);
});

it('zdroje vrací jen řádky daného člena, ne kolegy ze stejné firmy', function () {
    [$company] = Companies::two();
    $worker = Companies::user();
    $colleague = Companies::user();
    Companies::addMember($company, $worker);
    $colleagueMembership = Companies::addMember($company, $colleague);
    storedCalendarMember($company, $worker->id);
    MemberCalendarRows::insert($company, $colleagueMembership, 'busy_times', ['source' => 'said', 'during' => '[2026-11-02 09:00+01,2026-11-02 10:00+01)']);
    MemberCalendarRows::insert($company, $colleagueMembership, 'absences', ['state' => 'active', 'during' => '[2026-11-03,2026-11-05)']);
    $range = storedCalendarRange('2026-11-02 00:00', '2026-11-06 00:00');

    $own = storedCalendarSnapshot($company, $worker->id, $range);
    $theirs = storedCalendarSnapshot($company, $colleague->id, $range);

    expect($own->busyTimes)->toBe([])->and($own->absences)->toBe([])
        ->and($theirs->busyTimes)->toHaveCount(1)
        ->and(storedCalendarAbsences($theirs))->toBe(['2026-11-03–2026-11-05']);
});

it('nepřítomnost je ve dnech firmy: dotaz těsně po místní půlnoci (v UTC ještě předchozí den) ji najde, den návratu už ne', function () {
    [$company] = Companies::two();
    $worker = Companies::user();
    $membership = Companies::addMember($company, $worker);
    storedCalendarMember($company, $worker->id);
    MemberCalendarRows::insert($company, $membership, 'absences', ['state' => 'active', 'during' => '[2026-10-30,2026-11-03)']);
    MemberCalendarRows::insert($company, $membership, 'absences', ['state' => 'active', 'during' => '[2026-11-03,2026-11-04)']);
    MemberCalendarRows::insert($company, $membership, 'absences', ['state' => 'active', 'during' => '[2026-11-04,2026-11-06)']);
    $range = storedCalendarRange('2026-11-03 00:30', '2026-11-03 01:00');

    expect($range->start->toIso8601String())->toBe('2026-11-02T23:30:00+00:00')
        ->and(storedCalendarAbsences(storedCalendarSnapshot($company, $worker->id, $range)))->toBe(['2026-11-03–2026-11-04']);
});

it('obsazení přes půlnoc vrátí zdroj celé a volno začne jeho koncem', function () {
    [$company] = Companies::two();
    $worker = Companies::user();
    $membership = Companies::addMember($company, $worker);
    storedCalendarMember($company, $worker->id);
    MemberCalendarRows::insert($company, $membership, 'busy_times', ['source' => 'external_calendar', 'during' => '[2026-11-02 22:00+01,2026-11-03 09:00+01)']);
    MemberCalendarRows::insert($company, $membership, 'busy_times', ['source' => 'said', 'during' => '[2026-11-05 09:00+01,2026-11-05 10:00+01)']);
    $range = storedCalendarRange('2026-11-03 08:00', '2026-11-03 12:00');

    $busy = storedCalendarSnapshot($company, $worker->id, $range)->busyTimes;

    expect(array_map(fn (TimeRange $time) => [$time->start->toIso8601String(), $time->end->toIso8601String()], $busy))
        ->toBe([['2026-11-02T21:00:00+00:00', '2026-11-03T08:00:00+00:00']])
        ->and(storedCalendarWindows($company, $worker->id, $range))->toBe(['2026-11-03 09:00–2026-11-03 16:00']);
});

it('ukončená nepřítomnost zůstane záznamem, ale žádný den nezabírá', function () {
    [$company] = Companies::two();
    $worker = Companies::user();
    $membership = Companies::addMember($company, $worker);
    storedCalendarMember($company, $worker->id);
    MemberCalendarRows::insert($company, $membership, 'absences', ['state' => 'ended', 'during' => '[2026-11-03,2026-11-05)', 'version' => 2]);
    $range = storedCalendarRange('2026-11-03 00:00', '2026-11-04 00:00');

    expect(storedCalendarAbsences(storedCalendarSnapshot($company, $worker->id, $range)))->toBe(['2026-11-03–2026-11-05 ukončená'])
        ->and(storedCalendarWindows($company, $worker->id, $range))->toBe(['2026-11-03 08:00–2026-11-03 16:00']);
});
