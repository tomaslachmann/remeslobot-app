<?php

use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseHolidayCalendar;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

it('tabulka svátků má 13 dnů v každém roce 2026–2035 včetně Velikonoc', function () {
    $roky = DB::table('holidays')
        ->selectRaw('extract(year from date)::int as rok, count(*) as pocet')
        ->groupBy('rok')
        ->pluck('pocet', 'rok')
        ->all();

    foreach (range(2026, 2035) as $rok) {
        expect($roky[$rok] ?? 0)->toBe(13);
    }

    $velikonoce = DB::table('holidays')
        ->whereIn('name', ['Velký pátek', 'Velikonoční pondělí'])
        ->whereBetween('date', ['2026-01-01', '2035-12-31'])
        ->orderBy('date')
        ->pluck('date')
        ->all();

    expect($velikonoce)->toBe([
        '2026-04-03', '2026-04-06', '2027-03-26', '2027-03-29', '2028-04-14',
        '2028-04-17', '2029-03-30', '2029-04-02', '2030-04-19', '2030-04-22',
        '2031-04-11', '2031-04-14', '2032-03-26', '2032-03-29', '2033-04-15',
        '2033-04-18', '2034-04-07', '2034-04-10', '2035-03-23', '2035-03-26',
    ]);
});

it('aplikace do tabulky svátků nezapíše', function (string $sql) {
    expect(fn () => DB::statement($sql))->toThrow(QueryException::class, 'permission denied');
})->with([
    'insert' => "insert into holidays (date, name) values ('2040-01-01', 'x')",
    'update' => "update holidays set name = 'x' where date = '2026-12-24'",
    'delete' => "delete from holidays where date = '2026-12-24'",
    // TRUNCATE aplikace nemá ani u ostatních tabulek; případ hlídá budoucí změnu výchozích práv.
    'truncate' => 'truncate table holidays',
]);

it('rok, který tabulka nepokrývá, je chyba, ne „žádný svátek“', function () {
    expect(fn () => app(HolidayCalendar::class)->isHoliday(LocalDate::fromString('2099-12-24')))->toThrow(RuntimeException::class, '2099');
});

it('rok, který tabulka pokrývá jen zčásti, je chyba, ne „žádný svátek“', function () {
    // Aplikace do tabulky nezapíše; řádek vloží vlastník a po testu ho smaže.
    $vlastnik = DB::connection(Connections::OWNER);
    $vlastnik->table('holidays')->insert(['date' => '2040-01-01', 'name' => 'Den obnovy samostatného českého státu, Nový rok']);

    try {
        expect(fn () => app(HolidayCalendar::class)->isHoliday(LocalDate::fromString('2040-12-24')))->toThrow(RuntimeException::class, '2040');
    } finally {
        $vlastnik->table('holidays')->where('date', '2040-01-01')->delete();
    }
});

it('kalendář čte svátky z tabulky', function () {
    $kalendar = app(HolidayCalendar::class);

    expect($kalendar->isHoliday(LocalDate::fromString('2027-03-26')))->toBeTrue()
        ->and($kalendar->isHoliday(LocalDate::fromString('2027-03-25')))->toBeFalse();
});

it('kalendář svátků se nedrží déle než jeden požadavek nebo job', function () {
    $kalendar = app(HolidayCalendar::class);

    expect(app(HolidayCalendar::class))->toBe($kalendar);

    app()->forgetScopedInstances();

    expect(app(HolidayCalendar::class))->not->toBe($kalendar);
});

it('kontrola pokrytí projde, když tabulka pokrývá letošek a dva další roky', function () {
    Exceptions::fake();
    $this->travelTo('2033-12-31 23:00');

    $this->artisan('holidays:check-coverage')->assertSuccessful();

    Exceptions::assertNothingReported();
});

it('kontrola pokrytí nahlásí chybějící roky', function () {
    Exceptions::fake();
    $this->travelTo('2034-01-01 00:00');

    $this->artisan('holidays:check-coverage')->assertFailed();

    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'nepokrývá roky 2036.'));
});

it('kontrola pokrytí čte stejný kalendář jako aplikace', function () {
    expect(app(DatabaseHolidayCalendar::class))->toBe(app(HolidayCalendar::class));
});

it('kontrola pokrytí běží každý den', function () {
    $udalosti = collect(app(Schedule::class)->events())
        ->filter(fn ($udalost) => str_contains((string) $udalost->command, 'holidays:check-coverage'));

    expect($udalosti)->toHaveCount(1)
        ->and($udalosti->first()?->expression)->toBe('0 0 * * *');
});
