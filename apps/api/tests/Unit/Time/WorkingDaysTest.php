<?php

use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Tests\Support\FixedHolidays;

/*
 * Pracovní dny (#1896): pondělí až pátek mimo státní svátek; posun, nejbližší den před a po a `is`.
 */

function workingDaysOf(string $from, int $count, string ...$holidays): ?string
{
    $hours = WorkingHours::default(Timezone::fromName('Europe/Prague'));

    return WorkingDays::shift($hours, LocalDate::fromString($from), $count, new FixedHolidays(...$holidays))?->__toString();
}

it('is: pracovní den je všední den mimo svátek', function () {
    $hours = WorkingHours::default(Timezone::fromName('Europe/Prague'));
    $holidays = new FixedHolidays('2026-12-24');

    expect(WorkingDays::is($hours, LocalDate::fromString('2026-12-23'), $holidays))->toBeTrue()
        ->and(WorkingDays::is($hours, LocalDate::fromString('2026-12-24'), $holidays))->toBeFalse()
        ->and(WorkingDays::is($hours, LocalDate::fromString('2026-12-26'), $holidays))->toBeFalse();
});

it('previous přeskočí víkend i svátek a samotný den nebere', function () {
    $hours = WorkingHours::default(Timezone::fromName('Europe/Prague'));
    $holidays = new FixedHolidays('2026-12-24', '2026-12-25');

    expect((string) WorkingDays::previous($hours, LocalDate::fromString('2026-12-28'), $holidays))->toBe('2026-12-23')
        ->and((string) WorkingDays::previous($hours, LocalDate::fromString('2026-11-16'), new FixedHolidays))->toBe('2026-11-13')
        ->and((string) WorkingDays::next($hours, LocalDate::fromString('2026-12-23'), $holidays))->toBe('2026-12-28');
});

it('shift o nulu na svátku dá nejbližší pracovní den po něm, zpět přeskočí víkend i svátek', function () {
    expect(workingDaysOf('2026-12-24', 0, '2026-12-24', '2026-12-25'))->toBe('2026-12-28')
        ->and(workingDaysOf('2026-11-12', 0))->toBe('2026-11-12')
        ->and(workingDaysOf('2026-12-28', -1, '2026-12-24', '2026-12-25'))->toBe('2026-12-23')
        ->and(workingDaysOf('2026-11-15', -1))->toBe('2026-11-13')
        ->and(workingDaysOf('2026-11-13', 3))->toBe('2026-11-18');
});
