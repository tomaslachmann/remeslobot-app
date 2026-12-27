<?php

use App\Support\Time\LocalDate;

it('drží kalendářní den ve tvaru Y-m-d', function () {
    $day = LocalDate::fromString('2028-02-29');

    expect((string) $day)->toBe('2028-02-29')
        ->and([$day->year, $day->month, $day->day])->toBe([2028, 2, 29]);
});

it('odmítne datum v jiném tvaru než Y-m-d nebo den, který neexistuje', function (string $date) {
    LocalDate::fromString($date);
})->throws(InvalidArgumentException::class)->with([
    '2026-4-3', '2026-02-30', '2027-02-29', '2026-10-28 00:00:00', "2026-10-28\n", 'abcd', '0000-00-00', '',
]);

it('den v týdnu bere z kalendáře, ne z časového pásma', function (string $date, int $day) {
    expect(LocalDate::fromString($date)->dayOfWeek())->toBe($day);
})->with([
    'pátek, který v Pacific/Apia nenastal' => ['2011-12-30', 5],
    'sobota po něm' => ['2011-12-31', 6],
    'neděle' => ['2026-11-01', 7],
    'pondělí' => ['2026-11-02', 1],
]);

it('řadí kalendářní dny a přechází přes konec měsíce a přestupný den', function () {
    $leap = LocalDate::fromString('2028-02-28');
    expect((string) $leap->next())->toBe('2028-02-29')
        ->and((string) $leap->next()->next())->toBe('2028-03-01')
        ->and($leap->compare($leap->next()))->toBeLessThan(0)
        ->and($leap->compare($leap))->toBe(0);
});

it('předchozí den přechází přes začátek měsíce, roku i přestupný den', function (string $date, string $previous) {
    expect((string) LocalDate::fromString($date)->previous())->toBe($previous);
})->with([
    'začátek měsíce' => ['2026-11-01', '2026-10-31'],
    'začátek roku' => ['2027-01-01', '2026-12-31'],
    'po přestupném dni' => ['2028-03-01', '2028-02-29'],
    'den změny času' => ['2026-10-26', '2026-10-25'],
]);

it('první den následujícího měsíce', function (string $date, string $first) {
    expect((string) LocalDate::fromString($date)->firstOfNextMonth())->toBe($first);
})->with([
    'dlouhý měsíc od prvního' => ['2026-10-01', '2026-11-01'],
    'konec dlouhého měsíce' => ['2026-01-31', '2026-02-01'],
    'krátký únor' => ['2027-02-01', '2027-03-01'],
    'konec roku' => ['2026-12-31', '2027-01-01'],
]);

it('první den měsíce zůstane v témže měsíci a roce', function (string $date, string $first) {
    expect((string) LocalDate::fromString($date)->firstOfMonth())->toBe($first);
})->with([
    'první den' => ['2026-11-01', '2026-11-01'],
    'konec měsíce' => ['2026-11-30', '2026-11-01'],
    'přestupný den' => ['2028-02-29', '2028-02-01'],
    'konec roku' => ['2026-12-31', '2026-12-01'],
]);
