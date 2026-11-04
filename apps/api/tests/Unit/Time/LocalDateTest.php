<?php

use App\Support\Time\LocalDate;

it('drží kalendářní den ve tvaru Y-m-d', function () {
    $den = LocalDate::fromString('2028-02-29');

    expect((string) $den)->toBe('2028-02-29')
        ->and([$den->year, $den->month, $den->day])->toBe([2028, 2, 29]);
});

it('odmítne datum v jiném tvaru než Y-m-d nebo den, který neexistuje', function (string $datum) {
    LocalDate::fromString($datum);
})->throws(InvalidArgumentException::class)->with([
    '2026-4-3', '2026-02-30', '2027-02-29', '2026-10-28 00:00:00', "2026-10-28\n", 'abcd', '0000-00-00', '',
]);

it('den v týdnu bere z kalendáře, ne z časového pásma', function (string $datum, int $den) {
    expect(LocalDate::fromString($datum)->dayOfWeek())->toBe($den);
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

it('předchozí den přechází přes začátek měsíce, roku i přestupný den', function (string $datum, string $predchozi) {
    expect((string) LocalDate::fromString($datum)->previous())->toBe($predchozi);
})->with([
    'začátek měsíce' => ['2026-11-01', '2026-10-31'],
    'začátek roku' => ['2027-01-01', '2026-12-31'],
    'po přestupném dni' => ['2028-03-01', '2028-02-29'],
    'den změny času' => ['2026-10-26', '2026-10-25'],
]);
