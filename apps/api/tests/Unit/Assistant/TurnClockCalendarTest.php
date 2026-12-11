<?php

use App\Domain\Assistant\Subjects\TurnClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/*
 * Kalendář dní v kontextu tahu (#221): data a dny v týdnu dopředu, ať model „příští středu“ najde, ne počítá.
 */

it('dává čtrnáct dní od dneška včetně se správnými dny v týdnu', function () {
    $calendar = TurnClock::calendar(CarbonImmutable::parse('2026-11-16 10:00', 'Europe/Prague'));

    expect($calendar)->toHaveCount(14)
        ->and($calendar[0])->toBe(['date' => '2026-11-16', 'weekday' => 'pondělí', 'week' => 'tento týden'])
        ->and($calendar[2])->toBe(['date' => '2026-11-18', 'weekday' => 'středa', 'week' => 'tento týden'])
        ->and($calendar[9])->toBe(['date' => '2026-11-25', 'weekday' => 'středa', 'week' => 'příští týden'])
        ->and($calendar[13])->toBe(['date' => '2026-11-29', 'weekday' => 'neděle', 'week' => 'příští týden']);
});

it('přechází přes konec měsíce a roku', function () {
    $calendar = TurnClock::calendar(CarbonImmutable::parse('2026-12-29 08:00', 'Europe/Prague'));

    expect(array_column($calendar, 'date'))->toContain('2026-12-31', '2027-01-01', '2027-01-11')
        ->and($calendar[3])->toBe(['date' => '2027-01-01', 'weekday' => 'pátek', 'week' => 'tento týden']);
});

it('počítá dny v pásmu okamžiku, ne v UTC', function () {
    // 00:30 v Praze je v UTC ještě předchozí den, ale dnešek firmy je už pondělí 16. 11.
    $now = CarbonImmutable::parse('2026-11-16 00:30', 'Europe/Prague');

    expect(TurnClock::calendar($now)[0])->toBe(['date' => '2026-11-16', 'weekday' => 'pondělí', 'week' => 'tento týden']);
});

it('v neděli je dnešek ještě tento týden, hned druhý den už příští', function () {
    $calendar = TurnClock::calendar(CarbonImmutable::parse('2026-11-15 20:00', 'Europe/Prague'));

    expect($calendar[0])->toBe(['date' => '2026-11-15', 'weekday' => 'neděle', 'week' => 'tento týden'])
        ->and($calendar[1])->toBe(['date' => '2026-11-16', 'weekday' => 'pondělí', 'week' => 'příští týden'])
        ->and($calendar[7])->toBe(['date' => '2026-11-22', 'weekday' => 'neděle', 'week' => 'příští týden'])
        ->and($calendar[8])->toBe(['date' => '2026-11-23', 'weekday' => 'pondělí', 'week' => 'týden po příštím'])
        ->and($calendar[13]['week'])->toBe('týden po příštím');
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

it('týden začíná pondělím bez ohledu na jazyk Carbonu: neděle je ještě týden pondělka před ní', function () {
    $locale = Carbon::getLocale();
    Carbon::setLocale('en');

    try {
        $sunday = CarbonImmutable::parse('2026-11-15 20:00', 'Europe/Prague');

        expect(TurnClock::weekLabel($sunday, $sunday->addDay()))->toBe('příští týden')
            ->and(TurnClock::weekLabel($sunday, $sunday->subDays(6)))->toBe('tento týden');
    } finally {
        Carbon::setLocale($locale);
    }
});
