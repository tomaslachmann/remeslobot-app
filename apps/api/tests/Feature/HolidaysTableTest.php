<?php

use App\Support\Time\HolidayCalendar;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('tabulka svátků má 13 dnů v každém roce 2026–2035 včetně Velikonoc', function () {
    $roky = DB::table('holidays')
        ->selectRaw('extract(year from date)::int as rok, count(*) as pocet')
        ->groupBy('rok')
        ->pluck('pocet', 'rok')
        ->all();

    foreach (range(2026, 2035) as $rok) {
        expect($roky[$rok] ?? 0)->toBe(13);
    }

    $velikonoce = DB::table('holidays')->whereIn('name', ['Velký pátek', 'Velikonoční pondělí'])->orderBy('date')->pluck('date')->all();

    expect($velikonoce)->toBe([
        '2026-04-03', '2026-04-06', '2027-03-26', '2027-03-29', '2028-04-14',
        '2028-04-17', '2029-03-30', '2029-04-02', '2030-04-19', '2030-04-22',
        '2031-04-11', '2031-04-14', '2032-03-26', '2032-03-29', '2033-04-15',
        '2033-04-18', '2034-04-07', '2034-04-10', '2035-03-23', '2035-03-26',
    ]);
});

it('tabulka svátků pokrývá aspoň tři roky dopředu (jinak přidej migraci)', function () {
    $posledni = (int) substr((string) DB::table('holidays')->max('date'), 0, 4);

    expect($posledni)->toBeGreaterThanOrEqual((int) now()->year + 3);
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
    expect(fn () => app(HolidayCalendar::class)->isHoliday('2099-12-24'))->toThrow(RuntimeException::class, '2099');
});

it('kalendář odmítne datum v jiném tvaru než Y-m-d', function (string $datum) {
    app(HolidayCalendar::class)->isHoliday($datum);
})->throws(InvalidArgumentException::class)->with(['2026-12-24 00:00:00', '2026-12-4', 'abcd', '2026-02-30', '0000-00-00']);

it('kalendář čte svátky z tabulky', function () {
    $kalendar = app(HolidayCalendar::class);

    expect($kalendar->isHoliday('2027-03-26'))->toBeTrue()
        ->and($kalendar->isHoliday('2027-03-25'))->toBeFalse();
});
