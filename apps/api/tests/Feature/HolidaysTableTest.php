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

    expect(array_slice($velikonoce, 0, 10))->toBe([
        '2026-04-03', '2026-04-06', '2027-03-26', '2027-03-29', '2028-04-14',
        '2028-04-17', '2029-03-30', '2029-04-02', '2030-04-19', '2030-04-22',
    ]);
});

it('tabulka svátků pokrývá aspoň tři roky dopředu (jinak přidej migraci)', function () {
    $posledni = (int) substr((string) DB::table('holidays')->max('date'), 0, 4);

    expect($posledni)->toBeGreaterThanOrEqual((int) now()->year + 3);
});

it('aplikace do tabulky svátků nezapíše', function () {
    expect(fn () => DB::table('holidays')->where('date', '2026-12-24')->delete())->toThrow(QueryException::class);
});

it('kalendář čte svátky z tabulky', function () {
    $kalendar = app(HolidayCalendar::class);

    expect($kalendar->isHoliday('2027-03-26'))->toBeTrue()
        ->and($kalendar->isHoliday('2027-03-25'))->toBeFalse();
});
