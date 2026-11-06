<?php

use App\Support\Time\LocalTime;

it('drží místní čas ve tvaru H:i, 24:00 je konec dne', function (string $time, int $seconds) {
    $local = LocalTime::fromString($time);

    expect((string) $local)->toBe($time)
        ->and($local->secondsSinceMidnight())->toBe($seconds);
})->with([
    ['00:00', 0],
    ['07:30', 27000],
    ['23:59', 86340],
    ['24:00', 86400],
]);

it('odmítne čas mimo H:i', function (string $time) {
    LocalTime::fromString($time);
})->throws(InvalidArgumentException::class)->with(['7:00', '24:01', '25:00', '07:60', "07:00\n", '07:00:00', '', 'ab:cd']);
