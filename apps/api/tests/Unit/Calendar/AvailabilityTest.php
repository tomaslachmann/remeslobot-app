<?php

use App\Domain\Calendar\Absence;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\BookedTime;
use App\Domain\Calendar\CalendarSnapshot;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Tests\Support\FixedHolidays;

function calendarRange(string $start, string $end): TimeRange
{
    return new TimeRange(CarbonImmutable::parse($start), CarbonImmutable::parse($end));
}

function calendarSnapshot(array $week, int $minutes = 60, array $appointments = [], array $busy = [], array $absences = [], ?TimeRange $coverage = null): CalendarSnapshot
{
    return new CalendarSnapshot('00000000-0000-7000-8000-000000000001', Timezone::fromName('Europe/Prague'), $week, $minutes,
        $coverage ?? calendarRange('2025-01-01 UTC', '2037-01-01 UTC'), $appointments, $busy, $absences);
}

function slotStrings(array $slots): array
{
    return array_map(fn (TimeRange $slot) => [$slot->start->toIso8601String(), $slot->end->toIso8601String()], $slots);
}

it('vyloučí obsazeno a čekající i potvrzené termíny, vrátí celá volná okna', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '13:00']]], 30, [
        new BookedTime(calendarRange('2026-11-02 09:00+01:00', '2026-11-02 09:30+01:00'), AppointmentState::AwaitingTradesman),
        new BookedTime(calendarRange('2026-11-02 10:00+01:00', '2026-11-02 10:30+01:00'), AppointmentState::AwaitingCustomer),
        new BookedTime(calendarRange('2026-11-02 11:00+01:00', '2026-11-02 11:30+01:00'), AppointmentState::Agreed),
        new BookedTime(calendarRange('2026-11-02 08:00+01:00', '2026-11-02 09:00+01:00'), AppointmentState::Released),
        new BookedTime(calendarRange('2026-11-02 09:30+01:00', '2026-11-02 10:00+01:00'), AppointmentState::Cancelled),
    ], [calendarRange('2026-11-02 12:00+01:00', '2026-11-02 13:00+01:00')]);
    $slots = (new Availability(new FixedHolidays))->slots($calendar, calendarRange('2026-11-02 08:00+01:00', '2026-11-02 13:00+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-11-02T07:00:00+00:00', '2026-11-02T08:00:00+00:00'],
        ['2026-11-02T08:30:00+00:00', '2026-11-02T09:00:00+00:00'],
        ['2026-11-02T09:30:00+00:00', '2026-11-02T10:00:00+00:00'],
        ['2026-11-02T10:30:00+00:00', '2026-11-02T11:00:00+00:00'],
    ]);
});

it('rozsah je filtr nad celými okny a krátké obsazení neposouvá jejich hranice', function () {
    $availability = new Availability(new FixedHolidays);
    $range = calendarRange('2026-11-02 09:13:27.5+01:00', '2026-11-02 10:13+01:00');
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], busy: [calendarRange('2026-11-02 08:00+01:00', '2026-11-02 08:07+01:00')]);
    expect(slotStrings($availability->slots($calendar, $range)))->toBe([
        ['2026-11-02T07:07:00+00:00', '2026-11-02T11:00:00+00:00'],
    ]);
});

it('okno bez průniku s dotazem nevrací ani když je stejný pracovní den', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], busy: [calendarRange('2026-11-02 09:00+01:00', '2026-11-02 10:00+01:00')]);
    $range = calendarRange('2026-11-02 10:00+01:00', '2026-11-02 11:00+01:00');
    expect(slotStrings((new Availability(new FixedHolidays))->slots($calendar, $range)))->toBe([
        ['2026-11-02T09:00:00+00:00', '2026-11-02T11:00:00+00:00'],
    ]);
});

it('do pátku včetně nenabídne žádné okno a první vrátí v den návratu', function () {
    $absence = new Absence(LocalDate::fromString('2026-10-30'), LocalDate::fromString('2026-11-07'), true);
    $calendar = calendarSnapshot([1 => [['08:00', '09:00']], 5 => [['08:00', '09:00']], 6 => [['08:00', '09:00']]], absences: [$absence]);
    $slots = (new Availability(new FixedHolidays))->slots($calendar, calendarRange('2026-11-02 00:00+01:00', '2026-11-08 00:00+01:00'));
    expect(slotStrings($slots))->toBe([['2026-11-07T07:00:00+00:00', '2026-11-07T08:00:00+00:00']]);
});

it('neblokuje skončenou nepřítomnost', function () {
    $absence = new Absence(LocalDate::fromString('2026-11-02'), LocalDate::fromString('2026-11-03'), false);
    $calendar = calendarSnapshot([1 => [['08:00', '09:00']]], absences: [$absence]);
    expect((new Availability(new FixedHolidays))->slots($calendar, calendarRange('2026-11-02 00:00+01:00', '2026-11-03 00:00+01:00')))->toHaveCount(1);
});

it('přeskočí svátek a respektuje přechod na zimní čas', function () {
    $calendar = calendarSnapshot([5 => [['08:00', '09:00']], 1 => [['08:00', '09:00']], 3 => [['08:00', '09:00']]]);
    $slots = (new Availability(new FixedHolidays('2026-10-28')))->slots($calendar, calendarRange('2026-10-23 00:00+02:00', '2026-10-29 00:00+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-10-23T06:00:00+00:00', '2026-10-23T07:00:00+00:00'],
        ['2026-10-26T07:00:00+00:00', '2026-10-26T08:00:00+00:00'],
    ]);
});

it('pracovní okno odpovídá skutečným okamžikům při změně času', function (string $date, array $expected) {
    $calendar = calendarSnapshot([7 => [['01:00', '04:00']]], 60);
    $slots = (new Availability(new FixedHolidays))->slots($calendar, calendarRange($date.' 00:00 Europe/Prague', $date.' 05:00 UTC'));
    expect(slotStrings($slots))->toBe([$expected]);
})->with([
    'jaro' => ['2027-03-28', ['2027-03-28T00:00:00+00:00', '2027-03-28T02:00:00+00:00']],
    'podzim' => ['2026-10-25', ['2026-10-24T23:00:00+00:00', '2026-10-25T03:00:00+00:00']],
]);

it('obsazení přes opakovanou hodinu rozdělí okno podle skutečných okamžiků', function () {
    $busy = calendarRange('2026-10-25 00:45 UTC', '2026-10-25 01:15 UTC');
    $calendar = calendarSnapshot([7 => [['01:00', '04:00']]], busy: [$busy]);
    $range = calendarRange('2026-10-25 00:00 Europe/Prague', '2026-10-25 05:00 UTC');
    expect(slotStrings((new Availability(new FixedHolidays))->slots($calendar, $range)))->toBe([
        ['2026-10-24T23:00:00+00:00', '2026-10-25T00:45:00+00:00'],
        ['2026-10-25T01:15:00+00:00', '2026-10-25T03:00:00+00:00'],
    ]);
});

it('termín přes půlnoc zablokuje překrývající se část následujícího dne', function () {
    $appointment = new BookedTime(calendarRange('2026-11-01 23:00+01:00', '2026-11-02 08:30+01:00'), AppointmentState::Agreed);
    $calendar = calendarSnapshot([1 => [['08:00', '10:00']]], appointments: [$appointment]);
    $range = calendarRange('2026-11-02 00:00+01:00', '2026-11-03 00:00+01:00');
    expect(slotStrings((new Availability(new FixedHolidays))->slots($calendar, $range)))->toBe([
        ['2026-11-02T07:30:00+00:00', '2026-11-02T09:00:00+00:00'],
    ]);
});

it('odmítne snímek, který nepokrývá celý dotaz nebo celý dotčený pracovní úsek', function (TimeRange $coverage, TimeRange $range) {
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], coverage: $coverage);
    expect(fn () => (new Availability(new FixedHolidays))->slots($calendar, $range))->toThrow(LogicException::class, 'nepokrývá');
})->with([
    'chybí konec dotazu' => [fn () => calendarRange('2026-11-02 08:00+01:00', '2026-11-02 09:00+01:00'), fn () => calendarRange('2026-11-02 08:00+01:00', '2026-11-02 10:00+01:00')],
    'chybí část pracovního úseku' => [fn () => calendarRange('2026-11-02 09:00+01:00', '2026-11-02 10:00+01:00'), fn () => calendarRange('2026-11-02 09:00+01:00', '2026-11-02 10:00+01:00')],
]);

it('odmítne neplatnou délku zaměření a prázdný interval', function () {
    expect(fn () => calendarSnapshot([1 => [['08:00', '10:00']]], 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => calendarRange('2026-11-02 09:00 UTC', '2026-11-02 09:00 UTC'))->toThrow(InvalidArgumentException::class);
});
