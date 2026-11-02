<?php

use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\TravelTimes;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Tests\Support\Calendar\FakeTravelTimes;

it('použije skutečné české svátky z databáze', function () {
    app()->instance(TravelTimes::class, new FakeTravelTimes);
    $calendar = new CalendarSnapshot('00000000-0000-7000-8000-000000000001', Timezone::fromName('Europe/Prague'), [2 => [['08:00', '09:00']], 3 => [['08:00', '09:00']]], 60, [], [], []);
    $range = new TimeRange(CarbonImmutable::parse('2026-10-27 00:00 Europe/Prague'), CarbonImmutable::parse('2026-10-29 00:00 Europe/Prague'));
    $slots = app(Availability::class)->slots($calendar, AppointmentKind::Survey, $range);
    expect($slots)->toHaveCount(1)
        ->and($slots[0]->start->toIso8601String())->toBe('2026-10-27T07:00:00+00:00');
});

it('neúplné svátky nevyhodnotí jako volný den', function () {
    app()->instance(TravelTimes::class, new FakeTravelTimes);
    $calendar = new CalendarSnapshot('00000000-0000-7000-8000-000000000001', Timezone::fromName('Europe/Prague'), [1 => [['08:00', '09:00']]], 60, [], [], []);
    $range = new TimeRange(CarbonImmutable::parse('2036-01-07 00:00 Europe/Prague'), CarbonImmutable::parse('2036-01-08 00:00 Europe/Prague'));
    expect(fn () => app(Availability::class)->slots($calendar, AppointmentKind::Survey, $range))->toThrow(RuntimeException::class, 'Svátky pro rok 2036');
});
