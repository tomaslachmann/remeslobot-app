<?php

use App\Domain\Assistant\Subjects\TurnClock;
use Carbon\CarbonImmutable;

/*
 * Kalendář dní v kontextu tahu (#221): data a dny v týdnu dopředu, ať model „příští středu“ najde, ne počítá.
 */

it('dává čtrnáct dní od dneška včetně se správnými dny v týdnu', function () {
    $calendar = TurnClock::calendar(CarbonImmutable::parse('2026-11-16 10:00', 'Europe/Prague'));

    expect($calendar)->toHaveCount(14)
        ->and($calendar[0])->toBe(['date' => '2026-11-16', 'weekday' => 'pondělí'])
        ->and($calendar[2])->toBe(['date' => '2026-11-18', 'weekday' => 'středa'])
        ->and($calendar[9])->toBe(['date' => '2026-11-25', 'weekday' => 'středa'])
        ->and($calendar[13])->toBe(['date' => '2026-11-29', 'weekday' => 'neděle']);
});

it('přechází přes konec měsíce a roku', function () {
    $calendar = TurnClock::calendar(CarbonImmutable::parse('2026-12-29 08:00', 'Europe/Prague'));

    expect(array_column($calendar, 'date'))->toContain('2026-12-31', '2027-01-01', '2027-01-11')
        ->and($calendar[3])->toBe(['date' => '2027-01-01', 'weekday' => 'pátek']);
});

it('počítá dny v pásmu okamžiku, ne v UTC', function () {
    // 00:30 v Praze je v UTC ještě předchozí den, ale dnešek firmy je už pondělí 16. 11.
    $now = CarbonImmutable::parse('2026-11-16 00:30', 'Europe/Prague');

    expect(TurnClock::calendar($now)[0])->toBe(['date' => '2026-11-16', 'weekday' => 'pondělí']);
});

it('přes přechod letního času nevynechá ani nezdvojí den', function (string $start) {
    $calendar = TurnClock::calendar(CarbonImmutable::parse($start, 'Europe/Prague'));
    $expected = array_map(fn (int $i) => CarbonImmutable::parse($start, 'Europe/Prague')->startOfDay()->addDays($i)->format('Y-m-d'), range(0, 13));

    expect(array_column($calendar, 'date'))->toBe($expected);
})->with(['jaro 2026-03-29' => '2026-03-25 10:00', 'podzim 2026-10-25' => '2026-10-21 23:30']);

it('den okamžiku nese kalendář hned za dneškem a dnem v týdnu', function () {
    $day = TurnClock::day(CarbonImmutable::parse('2026-11-16 10:00', 'Europe/Prague'));

    expect(array_keys($day))->toBe(['today', 'weekday', 'calendar'])
        ->and($day['calendar'])->toHaveCount(14);
});
