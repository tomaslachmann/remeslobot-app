<?php

use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalTime;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;
use Tests\Support\PevneSvatky;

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

    expect($doba->on('2026-10-28', new PevneSvatky('2026-10-28')))->toBe([])
        ->and($doba->on('2026-10-27', new PevneSvatky('2026-10-28')))->toHaveCount(1);
});

it('celý úsek se převádí do UTC podle letního a zimního času', function () {
    $doba = WorkingHours::default('Europe/Prague');

    [[$letoOd, $letoDo]] = $doba->on('2026-10-23', new PevneSvatky);
    [[$zimaOd, $zimaDo]] = $doba->on('2026-10-26', new PevneSvatky);

    expect($letoOd->toIso8601String())->toBe('2026-10-23T05:00:00+00:00')
        ->and($letoDo->toIso8601String())->toBe('2026-10-23T15:00:00+00:00')
        ->and($zimaOd->toIso8601String())->toBe('2026-10-26T06:00:00+00:00')
        ->and($zimaDo->toIso8601String())->toBe('2026-10-26T16:00:00+00:00');
});

it('jarní mezera úsek jen zkrátí nebo vyřadí, nikdy neprodlouží ani nepřekryje', function (array $useky, array $ocekavane) {
    $doba = new WorkingHours('Europe/Prague', [7 => $useky]);

    $vysledek = array_map(fn ($u) => [$u[0]->format('H:i'), $u[1]->format('H:i')], $doba->on('2027-03-28', new PevneSvatky));

    expect($vysledek)->toBe($ocekavane);
})->with([
    'úsek celý v mezeře vypadne' => [[['02:30', '03:00']], []],
    'konec v mezeře: 01:30 SEČ až přechod' => [[['01:30', '02:30']], [['00:30', '01:00']]],
    'začátek v mezeře: přechod až 05:00 SELČ' => [[['02:30', '05:00']], [['01:00', '03:00']]],
    'navazující úseky se nepřekryjí' => [[['01:00', '02:30'], ['03:00', '04:00']], [['00:00', '01:00'], ['01:00', '02:00']]],
    'mimo mezeru beze změny' => [[['01:00', '01:30'], ['04:00', '05:00']], [['00:00', '00:30'], ['02:00', '03:00']]],
]);

it('v Praze se v podzimní dvojí hodině bere druhý výskyt (zimní čas)', function () {
    $doba = new WorkingHours('Europe/Prague', [7 => [['01:00', '02:30']]]);

    [[$od, $do]] = $doba->on('2026-10-25', new PevneSvatky);

    expect($od->toIso8601String())->toBe('2026-10-24T23:00:00+00:00')
        ->and($do->toIso8601String())->toBe('2026-10-25T01:30:00+00:00');
});

it('víkend nemá ve výchozí pracovní době žádné úseky', function () {
    expect(WorkingHours::default('Europe/Prague')->on('2026-10-31', new PevneSvatky))->toBe([]);
});

it('odmítne nesmyslnou pracovní dobu', function (string $pasmo, array $tyden) {
    new WorkingHours($pasmo, $tyden);
})->throws(InvalidArgumentException::class)->with([
    'konec před začátkem' => ['Europe/Prague', [1 => [['17:00', '07:00']]]],
    'neexistující minuta' => ['Europe/Prague', [1 => [['07:75', '17:00']]]],
    'neznámé pásmo' => ['Europe/Praha', [1 => [['07:00', '17:00']]]],
    'překryv úseků' => ['Europe/Prague', [1 => [['11:00', '17:00'], ['07:00', '12:00']]]],
    'den 8' => ['Europe/Prague', [8 => [['07:00', '17:00']]]],
    'koncový nový řádek' => ['Europe/Prague', [1 => [['07:00', "17:00\n"]]]],
    'pevný offset' => ['+01:00', [1 => [['07:00', '17:00']]]],
    'zkratka' => ['CEST', [1 => [['07:00', '17:00']]]],
    'zkratka ze seznamu pásem s pevným posunem' => ['CET', [1 => [['07:00', '17:00']]]],
    'americká zkratka ze seznamu pásem' => ['EST', [1 => [['07:00', '17:00']]]],
]);

it('den firmy počítá jen v IANA pásmu', function (string $pasmo) {
    LocalTime::localDate(CarbonImmutable::parse('2026-07-05 22:30', 'UTC'), $pasmo);
})->throws(InvalidArgumentException::class)->with(['CET', 'CEST', '+02:00', 'Europe/Praha', 'Etc/GMT+1', 'Etc/GMT-2']);

it('UTC je platné pásmo', function () {
    expect(LocalTime::localDate(CarbonImmutable::parse('2026-07-05 22:30', 'UTC'), 'UTC'))->toBe('2026-07-05');
});

it('odmítne datum v jiném tvaru než Y-m-d', function (string $datum) {
    WorkingHours::default('Europe/Prague')->on($datum, new PevneSvatky);
})->throws(InvalidArgumentException::class)->with(['2026-4-3', '2026-02-30', '2026-10-28 00:00:00']);

it('přijme i zpětně kompatibilní název pásma', function () {
    expect(WorkingHours::default('Europe/Kiev')->timezone)->toBe('Europe/Kiev');
});

it('přechod o půlnoci: úsek v mezeře vypadne, navazující se nezdvojí', function (array $useky, array $ocekavane) {
    $doba = new WorkingHours('America/Santiago', [7 => $useky]);

    $vysledek = array_map(fn ($u) => [$u[0]->toIso8601String(), $u[1]->toIso8601String()], $doba->on('2026-09-06', new PevneSvatky));

    expect($vysledek)->toBe($ocekavane);
})->with([
    'úsek celý v mezeře' => [[['00:00', '00:30']], []],
    'začátek v mezeře' => [[['00:30', '01:30']], [['2026-09-06T04:00:00+00:00', '2026-09-06T04:30:00+00:00']]],
    'mezera a navazující úsek' => [[['00:00', '00:30'], ['01:00', '01:30']], [['2026-09-06T04:00:00+00:00', '2026-09-06T04:30:00+00:00']]],
]);

it('den bez pracovní doby se na svátky neptá', function () {
    $kalendar = new class implements HolidayCalendar
    {
        public function isHoliday(string $date): bool
        {
            throw new RuntimeException('nemělo se ptát');
        }
    };

    expect(WorkingHours::default('Europe/Prague')->on('2036-01-05', $kalendar))->toBe([]);
});
