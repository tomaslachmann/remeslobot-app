<?php

use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalTime;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

function svatky(string ...$dny): HolidayCalendar
{
    return new class($dny) implements HolidayCalendar
    {
        /** @param list<string> $dny */
        public function __construct(private array $dny) {}

        public function isHoliday(string $date): bool
        {
            return in_array($date, $this->dny, true);
        }
    };
}

it('den firmy odpovídá místnímu času i přes změnu času', function (string $utc, string $den) {
    expect(LocalTime::localDate(CarbonImmutable::parse($utc, 'UTC'), 'Europe/Prague'))->toBe($den);
})->with([
    'sobota před změnou, 23:30 letního času' => ['2026-10-24 21:30', '2026-10-24'],
    'neděle změny, 23:30 zimního času' => ['2026-10-25 22:30', '2026-10-25'],
    'neděle změny, 0:30 po půlnoci letního času' => ['2026-10-24 22:30', '2026-10-25'],
    'jarní změna, 23:30 letního času' => ['2027-03-28 21:30', '2027-03-28'],
    'silvestr 23:59 místně' => ['2026-12-31 22:59', '2026-12-31'],
]);

it('ve svátek pracovní doba neexistuje', function () {
    $doba = WorkingHours::default('Europe/Prague');

    expect($doba->on('2026-10-28', svatky('2026-10-28')))->toBe([])
        ->and($doba->on('2026-10-27', svatky('2026-10-28')))->toHaveCount(1);
});

it('celý úsek se převádí do UTC podle letního a zimního času', function () {
    $doba = WorkingHours::default('Europe/Prague');

    [[$letoOd, $letoDo]] = $doba->on('2026-10-23', svatky());
    [[$zimaOd, $zimaDo]] = $doba->on('2026-10-26', svatky());

    expect($letoOd->toIso8601String())->toBe('2026-10-23T05:00:00+00:00')
        ->and($letoDo->toIso8601String())->toBe('2026-10-23T15:00:00+00:00')
        ->and($zimaOd->toIso8601String())->toBe('2026-10-26T06:00:00+00:00')
        ->and($zimaDo->toIso8601String())->toBe('2026-10-26T16:00:00+00:00');
});

it('úsek v jarní mezeře se zkrátí nebo vypadne, nikdy se neotočí', function () {
    $doba = new WorkingHours('Europe/Prague', [7 => [['01:00', '01:30'], ['02:30', '03:00'], ['04:00', '05:00']]]);

    $useky = array_map(fn ($u) => [$u[0]->toIso8601String(), $u[1]->toIso8601String()], $doba->on('2027-03-28', svatky()));

    expect($useky)->toBe([
        ['2027-03-28T00:00:00+00:00', '2027-03-28T00:30:00+00:00'],
        ['2027-03-28T02:00:00+00:00', '2027-03-28T03:00:00+00:00'],
    ]);
});

it('v podzimní dvojí hodině bere druhý výskyt (zimní čas)', function () {
    $doba = new WorkingHours('Europe/Prague', [7 => [['01:00', '02:30']]]);

    [[$od, $do]] = $doba->on('2026-10-25', svatky());

    expect($od->toIso8601String())->toBe('2026-10-24T23:00:00+00:00')
        ->and($do->toIso8601String())->toBe('2026-10-25T01:30:00+00:00');
});

it('víkend nemá ve výchozí pracovní době žádné úseky', function () {
    expect(WorkingHours::default('Europe/Prague')->on('2026-10-31', svatky()))->toBe([]);
});

it('odmítne nesmyslnou pracovní dobu', function (string $pasmo, array $tyden) {
    new WorkingHours($pasmo, $tyden);
})->throws(InvalidArgumentException::class)->with([
    'konec před začátkem' => ['Europe/Prague', [1 => [['17:00', '07:00']]]],
    'neexistující minuta' => ['Europe/Prague', [1 => [['07:75', '17:00']]]],
    'neznámé pásmo' => ['Europe/Praha', [1 => [['07:00', '17:00']]]],
    'překryv úseků' => ['Europe/Prague', [1 => [['11:00', '17:00'], ['07:00', '12:00']]]],
    'den 8' => ['Europe/Prague', [8 => [['07:00', '17:00']]]],
]);

it('odmítne datum v jiném tvaru než Y-m-d', function (string $datum) {
    WorkingHours::default('Europe/Prague')->on($datum, svatky());
})->throws(InvalidArgumentException::class)->with(['2026-4-3', '2026-02-30', '2026-10-28 00:00:00']);
