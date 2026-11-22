<?php

use App\Domain\Calendar\WindowExtent;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/*
 * Jakou část pracovního dne volné okno zabírá (#602): z toho aplikace skládá „Celý den“ a „Od 11:00“.
 */

function extentRange(string $start, string $end): TimeRange
{
    return new TimeRange(CarbonImmutable::parse("2026-11-10 {$start}+01:00"), CarbonImmutable::parse("2026-11-10 {$end}+01:00"));
}

it('okno je celý den, do konce, od začátku, nebo část podle pracovních úseků dne', function (string $start, string $end, WindowExtent $extent) {
    expect(WindowExtent::of(extentRange($start, $end), [extentRange('07:00', '17:00')]))->toBe($extent);
})->with([
    'celý den' => ['07:00', '17:00', WindowExtent::WholeDay],
    'do konce' => ['11:00', '17:00', WindowExtent::UntilEnd],
    'od začátku' => ['07:00', '14:00', WindowExtent::FromStart],
    'část' => ['09:00', '14:00', WindowExtent::Part],
]);

it('den s přestávkou: celý úsek není celý den; den bez pracovní doby je část', function () {
    $day = [extentRange('07:00', '11:00'), extentRange('12:00', '17:00')];

    expect(WindowExtent::of(extentRange('07:00', '11:00'), $day))->toBe(WindowExtent::FromStart)
        ->and(WindowExtent::of(extentRange('12:00', '17:00'), $day))->toBe(WindowExtent::UntilEnd)
        ->and(WindowExtent::of(extentRange('07:00', '17:00'), []))->toBe(WindowExtent::Part);
});
