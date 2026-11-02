<?php

use App\Domain\Calendar\Absence;
use App\Domain\Calendar\Appointment;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\Survey\Survey;
use App\Domain\Calendar\TimeRange;
use App\Domain\Calendar\Work\Work;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Tests\Support\PevneSvatky;

function calendarRange(string $start, string $end): TimeRange
{
    return new TimeRange(CarbonImmutable::parse($start), CarbonImmutable::parse($end));
}

function calendarSnapshot(array $week, int $minutes = 60, array $appointments = [], array $busy = [], array $absences = []): CalendarSnapshot
{
    return new CalendarSnapshot(Timezone::fromName('Europe/Prague'), $week, $minutes, $appointments, $busy, $absences);
}

function slotStrings(array $slots): array
{
    return array_map(fn (TimeRange $slot) => [$slot->start->toIso8601String(), $slot->end->toIso8601String()], $slots);
}

it('vyloučí obsazeno, čekající i potvrzené termíny a řadí zaměření dle nastavení firmy', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '13:00']]], 30, [
        new Appointment(calendarRange('2026-11-02 09:00+01:00', '2026-11-02 09:30+01:00'), AppointmentState::AwaitingTradesman),
        new Appointment(calendarRange('2026-11-02 10:00+01:00', '2026-11-02 10:30+01:00'), AppointmentState::AwaitingCustomer),
        new Appointment(calendarRange('2026-11-02 11:00+01:00', '2026-11-02 11:30+01:00'), AppointmentState::Agreed),
        new Appointment(calendarRange('2026-11-02 08:00+01:00', '2026-11-02 08:30+01:00'), AppointmentState::Released),
        new Appointment(calendarRange('2026-11-02 08:30+01:00', '2026-11-02 09:00+01:00'), AppointmentState::Cancelled),
    ], [calendarRange('2026-11-02 12:00+01:00', '2026-11-02 13:00+01:00')]);
    $slots = (new Availability(new PevneSvatky))->slots($calendar, new Survey, calendarRange('2026-11-02 08:00+01:00', '2026-11-02 13:00+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-11-02T07:00:00+00:00', '2026-11-02T07:30:00+00:00'],
        ['2026-11-02T07:30:00+00:00', '2026-11-02T08:00:00+00:00'],
        ['2026-11-02T08:30:00+00:00', '2026-11-02T09:00:00+00:00'],
        ['2026-11-02T09:30:00+00:00', '2026-11-02T10:00:00+00:00'],
        ['2026-11-02T10:30:00+00:00', '2026-11-02T11:00:00+00:00'],
    ]);
});

it('do pátku včetně nenabídne žádný čas a vrátí první až v den návratu', function () {
    $absence = new Absence(LocalDate::fromString('2026-11-02'), LocalDate::fromString('2026-11-07'), true);
    $calendar = calendarSnapshot([1 => [['08:00', '09:00']], 5 => [['08:00', '09:00']], 6 => [['08:00', '09:00']]], absences: [$absence]);
    $slots = (new Availability(new PevneSvatky))->slots($calendar, new Survey, calendarRange('2026-11-02 00:00+01:00', '2026-11-08 00:00+01:00'));
    expect(slotStrings($slots))->toBe([['2026-11-07T07:00:00+00:00', '2026-11-07T08:00:00+00:00']]);
});

it('neblokuje skončenou nepřítomnost', function () {
    $absence = new Absence(LocalDate::fromString('2026-11-02'), LocalDate::fromString('2026-11-03'), false);
    $calendar = calendarSnapshot([1 => [['08:00', '09:00']]], absences: [$absence]);
    expect((new Availability(new PevneSvatky))->slots($calendar, new Survey, calendarRange('2026-11-02 00:00+01:00', '2026-11-03 00:00+01:00')))->toHaveCount(1);
});

it('přeskočí svátek a respektuje přechod na zimní čas', function () {
    $calendar = calendarSnapshot([5 => [['08:00', '09:00']], 1 => [['08:00', '09:00']], 3 => [['08:00', '09:00']]]);
    $slots = (new Availability(new PevneSvatky('2026-10-28')))->slots($calendar, new Survey, calendarRange('2026-10-23 00:00+02:00', '2026-10-29 00:00+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-10-23T06:00:00+00:00', '2026-10-23T07:00:00+00:00'],
        ['2026-10-26T07:00:00+00:00', '2026-10-26T08:00:00+00:00'],
    ]);
});

it('počítá jarní i podzimní změnu času jako skutečnou délku', function (string $date, array $expected) {
    $calendar = calendarSnapshot([7 => [['01:00', '04:00']]], 60);
    $slots = (new Availability(new PevneSvatky))->slots($calendar, new Survey, calendarRange($date.' 00:00 Europe/Prague', $date.' 05:00 UTC'));
    expect(slotStrings($slots))->toBe($expected);
})->with([
    'jaro' => ['2027-03-28', [['2027-03-28T00:00:00+00:00', '2027-03-28T01:00:00+00:00'], ['2027-03-28T01:00:00+00:00', '2027-03-28T02:00:00+00:00']]],
    'podzim' => ['2026-10-25', [['2026-10-24T23:00:00+00:00', '2026-10-25T00:00:00+00:00'], ['2026-10-25T00:00:00+00:00', '2026-10-25T01:00:00+00:00'], ['2026-10-25T01:00:00+00:00', '2026-10-25T02:00:00+00:00'], ['2026-10-25T02:00:00+00:00', '2026-10-25T03:00:00+00:00']]],
]);

it('omezuje výsledek rozsahem, řeší překryvy a navazující hranice', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], 30, busy: [
        calendarRange('2026-11-02 09:00+01:00', '2026-11-02 10:00+01:00'),
        calendarRange('2026-11-02 09:30+01:00', '2026-11-02 10:15+01:00'),
        calendarRange('2026-11-02 10:15+01:00', '2026-11-02 10:30+01:00'),
    ]);
    $slots = (new Availability(new PevneSvatky))->slots($calendar, new Survey, calendarRange('2026-11-02 08:30+01:00', '2026-11-02 11:15+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-11-02T07:30:00+00:00', '2026-11-02T08:00:00+00:00'],
        ['2026-11-02T09:30:00+00:00', '2026-11-02T10:00:00+00:00'],
    ]);
});

it('pro práci vrátí celé volné úseky bez pevné délky zaměření', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], 45, busy: [calendarRange('2026-11-02 09:00+01:00', '2026-11-02 10:00+01:00')]);
    $slots = (new Availability(new PevneSvatky))->slots($calendar, new Work, calendarRange('2026-11-02 08:00+01:00', '2026-11-02 12:00+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-11-02T07:00:00+00:00', '2026-11-02T08:00:00+00:00'],
        ['2026-11-02T09:00:00+00:00', '2026-11-02T11:00:00+00:00'],
    ]);
});

it('různá nastavení a obsazení firem se při výpočtu nemíchají', function () {
    $availability = new Availability(new PevneSvatky);
    $range = calendarRange('2026-11-02 08:00+01:00', '2026-11-02 10:00+01:00');
    $first = calendarSnapshot([1 => [['08:00', '10:00']]], 60, busy: [$range]);
    $second = calendarSnapshot([1 => [['08:00', '10:00']]], 30);
    expect($availability->slots($first, new Survey, $range))->toBe([])
        ->and($availability->slots($second, new Survey, $range))->toHaveCount(4);
});

it('odmítne neplatnou délku zaměření', function () {
    calendarSnapshot([1 => [['08:00', '10:00']]], 0);
})->throws(InvalidArgumentException::class);

it('odmítne prázdný nebo obrácený časový interval', function (string $start, string $end) {
    calendarRange($start, $end);
})->with([
    ['2026-11-02 09:00 UTC', '2026-11-02 09:00 UTC'],
    ['2026-11-02 10:00 UTC', '2026-11-02 09:00 UTC'],
])->throws(InvalidArgumentException::class);
