<?php

use App\Domain\Calendar\Absence;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\AvailabilityKinds\AvailabilityKinds;
use App\Domain\Calendar\AvailabilityKinds\Survey\SurveyAvailability;
use App\Domain\Calendar\AvailabilityKinds\Work\WorkAvailability;
use App\Domain\Calendar\BookedTime;
use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\TravelStatus;
use App\Domain\Calendar\TravelTimes;
use App\Domain\Calendar\TravelTimeUnknown;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Tests\Support\Calendar\FakeTravelTimes;
use Tests\Support\PevneSvatky;

function calendarRange(string $start, string $end): TimeRange
{
    return new TimeRange(CarbonImmutable::parse($start), CarbonImmutable::parse($end));
}

function calendarSnapshot(array $week, int $minutes = 60, array $appointments = [], array $busy = [], array $absences = []): CalendarSnapshot
{
    return new CalendarSnapshot('00000000-0000-7000-8000-000000000001', Timezone::fromName('Europe/Prague'), $week, $minutes, $appointments, $busy, $absences);
}

function calendarAvailability(HolidayCalendar $holidays): Availability
{
    return new Availability($holidays, new AvailabilityKinds([new SurveyAvailability, new WorkAvailability]), new FakeTravelTimes);
}

function slotStrings(array $slots): array
{
    return array_map(fn (TimeRange $slot) => [$slot->start->toIso8601String(), $slot->end->toIso8601String()], $slots);
}

it('vyloučí obsazeno, čekající i potvrzené termíny a řadí zaměření dle nastavení firmy', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '13:00']]], 30, [
        new BookedTime(calendarRange('2026-11-02 09:00+01:00', '2026-11-02 09:30+01:00'), AppointmentState::AwaitingTradesman),
        new BookedTime(calendarRange('2026-11-02 10:00+01:00', '2026-11-02 10:30+01:00'), AppointmentState::AwaitingCustomer),
        new BookedTime(calendarRange('2026-11-02 11:00+01:00', '2026-11-02 11:30+01:00'), AppointmentState::Agreed),
        new BookedTime(calendarRange('2026-11-02 08:00+01:00', '2026-11-02 08:30+01:00'), AppointmentState::Released),
        new BookedTime(calendarRange('2026-11-02 08:30+01:00', '2026-11-02 09:00+01:00'), AppointmentState::Cancelled),
    ], [calendarRange('2026-11-02 12:00+01:00', '2026-11-02 13:00+01:00')]);
    $slots = (calendarAvailability(new PevneSvatky))->slots($calendar, AppointmentKind::Survey, calendarRange('2026-11-02 08:00+01:00', '2026-11-02 13:00+01:00'));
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
    $slots = (calendarAvailability(new PevneSvatky))->slots($calendar, AppointmentKind::Survey, calendarRange('2026-11-02 00:00+01:00', '2026-11-08 00:00+01:00'));
    expect(slotStrings($slots))->toBe([['2026-11-07T07:00:00+00:00', '2026-11-07T08:00:00+00:00']]);
});

it('neblokuje skončenou nepřítomnost', function () {
    $absence = new Absence(LocalDate::fromString('2026-11-02'), LocalDate::fromString('2026-11-03'), false);
    $calendar = calendarSnapshot([1 => [['08:00', '09:00']]], absences: [$absence]);
    expect((calendarAvailability(new PevneSvatky))->slots($calendar, AppointmentKind::Survey, calendarRange('2026-11-02 00:00+01:00', '2026-11-03 00:00+01:00')))->toHaveCount(1);
});

it('přeskočí svátek a respektuje přechod na zimní čas', function () {
    $calendar = calendarSnapshot([5 => [['08:00', '09:00']], 1 => [['08:00', '09:00']], 3 => [['08:00', '09:00']]]);
    $slots = (calendarAvailability(new PevneSvatky('2026-10-28')))->slots($calendar, AppointmentKind::Survey, calendarRange('2026-10-23 00:00+02:00', '2026-10-29 00:00+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-10-23T06:00:00+00:00', '2026-10-23T07:00:00+00:00'],
        ['2026-10-26T07:00:00+00:00', '2026-10-26T08:00:00+00:00'],
    ]);
});

it('počítá jarní i podzimní změnu času jako skutečnou délku', function (string $date, array $expected) {
    $calendar = calendarSnapshot([7 => [['01:00', '04:00']]], 60);
    $slots = (calendarAvailability(new PevneSvatky))->slots($calendar, AppointmentKind::Survey, calendarRange($date.' 00:00 Europe/Prague', $date.' 05:00 UTC'));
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
    $slots = (calendarAvailability(new PevneSvatky))->slots($calendar, AppointmentKind::Survey, calendarRange('2026-11-02 08:30+01:00', '2026-11-02 11:15+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-11-02T07:30:00+00:00', '2026-11-02T08:00:00+00:00'],
        ['2026-11-02T09:30:00+00:00', '2026-11-02T10:00:00+00:00'],
    ]);
});

it('pro práci vrátí celé volné úseky bez pevné délky zaměření', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], 45, busy: [calendarRange('2026-11-02 09:00+01:00', '2026-11-02 10:00+01:00')]);
    $slots = (calendarAvailability(new PevneSvatky))->slots($calendar, AppointmentKind::Work, calendarRange('2026-11-02 08:00+01:00', '2026-11-02 12:00+01:00'));
    expect(slotStrings($slots))->toBe([
        ['2026-11-02T07:00:00+00:00', '2026-11-02T08:00:00+00:00'],
        ['2026-11-02T09:00:00+00:00', '2026-11-02T11:00:00+00:00'],
    ]);
});

it('výpočet různých vstupních snímků je nezávislý', function () {
    $availability = calendarAvailability(new PevneSvatky);
    $range = calendarRange('2026-11-02 08:00+01:00', '2026-11-02 10:00+01:00');
    $first = calendarSnapshot([1 => [['08:00', '10:00']]], 60, busy: [$range]);
    $second = calendarSnapshot([1 => [['08:00', '10:00']]], 30);
    expect($availability->slots($first, AppointmentKind::Survey, $range))->toBe([])
        ->and($availability->slots($second, AppointmentKind::Survey, $range))->toHaveCount(4);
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

it('nabízí stejné řádné začátky bez ohledu na sekundy rozsahu a krátké obsazení', function () {
    $availability = calendarAvailability(new PevneSvatky);
    $hours = [1 => [['08:00', '12:00']]];
    $range = calendarRange('2026-11-02 08:13:27.5+01:00', '2026-11-02 12:00+01:00');
    $empty = calendarSnapshot($hours);
    $busy = calendarSnapshot($hours, busy: [calendarRange('2026-11-02 08:00+01:00', '2026-11-02 08:07+01:00')]);
    $expected = [
        ['2026-11-02T08:00:00+00:00', '2026-11-02T09:00:00+00:00'],
        ['2026-11-02T09:00:00+00:00', '2026-11-02T10:00:00+00:00'],
        ['2026-11-02T10:00:00+00:00', '2026-11-02T11:00:00+00:00'],
    ];
    expect(slotStrings($availability->slots($empty, AppointmentKind::Survey, $range)))->toBe($expected)
        ->and(slotStrings($availability->slots($busy, AppointmentKind::Survey, $range)))->toBe($expected);
});

it('předá dojezdu člena, cíl a obsazené termíny a při neznámé trase nenabídne jistý čas', function () {
    $booking = new BookedTime(calendarRange('2026-11-02 08:00+01:00', '2026-11-02 09:00+01:00'), AppointmentState::Agreed, 'brno');
    $next = new BookedTime(calendarRange('2026-11-02 12:00+01:00', '2026-11-02 13:00+01:00'), AppointmentState::AwaitingCustomer, 'ostrava');
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], appointments: [$booking, $next]);
    $travel = new class implements TravelTimes
    {
        public array $calls = [];

        public function check(string $workerUserId, TimeRange $candidate, ?string $destination, array $appointments): TravelStatus
        {
            $this->calls[] = [$workerUserId, $destination, $appointments];

            return TravelStatus::Unknown;
        }
    };
    $availability = new Availability(new PevneSvatky, new AvailabilityKinds([new SurveyAvailability, new WorkAvailability]), $travel);
    expect(fn () => $availability->slots($calendar, AppointmentKind::Survey, calendarRange('2026-11-02 08:00+01:00', '2026-11-02 12:00+01:00'), 'olomouc'))
        ->toThrow(TravelTimeUnknown::class)
        ->and($travel->calls[0])->toBe([$calendar->workerUserId, 'olomouc', [$booking, $next]]);
});

it('práce nenabízí dobu při nepřítomnosti začínající před dotazem', function () {
    $absence = new Absence(LocalDate::fromString('2026-10-31'), LocalDate::fromString('2026-11-03'), true);
    $calendar = calendarSnapshot([1 => [['08:00', '12:00']]], absences: [$absence]);
    $range = calendarRange('2026-11-02 08:00+01:00', '2026-11-02 12:00+01:00');
    expect(calendarAvailability(new PevneSvatky)->slots($calendar, AppointmentKind::Work, $range))->toBe([]);
});

it('termín přes půlnoc zablokuje jen překrývající se čas následujícího dne', function () {
    $appointment = new BookedTime(calendarRange('2026-11-01 23:00+01:00', '2026-11-02 08:30+01:00'), AppointmentState::Agreed);
    $calendar = calendarSnapshot([1 => [['08:00', '10:00']]], 30, [$appointment]);
    $range = calendarRange('2026-11-02 00:00+01:00', '2026-11-03 00:00+01:00');
    expect(slotStrings(calendarAvailability(new PevneSvatky)->slots($calendar, AppointmentKind::Survey, $range)))->toBe([
        ['2026-11-02T07:30:00+00:00', '2026-11-02T08:00:00+00:00'],
        ['2026-11-02T08:00:00+00:00', '2026-11-02T08:30:00+00:00'],
        ['2026-11-02T08:30:00+00:00', '2026-11-02T09:00:00+00:00'],
    ]);
});

it('obsazení přes opakovanou hodinu vyřadí překrývající se časy v obou výskytech', function () {
    $busy = calendarRange('2026-10-25 00:45 UTC', '2026-10-25 01:15 UTC');
    $calendar = calendarSnapshot([7 => [['01:00', '04:00']]], 60, busy: [$busy]);
    $range = calendarRange('2026-10-25 00:00 Europe/Prague', '2026-10-25 05:00 UTC');
    expect(slotStrings(calendarAvailability(new PevneSvatky)->slots($calendar, AppointmentKind::Survey, $range)))->toBe([
        ['2026-10-24T23:00:00+00:00', '2026-10-25T00:00:00+00:00'],
        ['2026-10-25T02:00:00+00:00', '2026-10-25T03:00:00+00:00'],
    ]);
});

it('nedosažitelný termín vyřadí, ale další dosažitelný nabídne', function () {
    $calendar = calendarSnapshot([1 => [['08:00', '10:00']]]);
    $travel = new class implements TravelTimes
    {
        public function check(string $workerUserId, TimeRange $candidate, ?string $destination, array $appointments): TravelStatus
        {
            return $candidate->start->hour === 7 ? TravelStatus::Unreachable : TravelStatus::Reachable;
        }
    };
    $availability = new Availability(new PevneSvatky, new AvailabilityKinds([new SurveyAvailability, new WorkAvailability]), $travel);
    $range = calendarRange('2026-11-02 08:00+01:00', '2026-11-02 10:00+01:00');
    expect(slotStrings($availability->slots($calendar, AppointmentKind::Survey, $range, 'olomouc')))->toBe([
        ['2026-11-02T08:00:00+00:00', '2026-11-02T09:00:00+00:00'],
    ]);
});
