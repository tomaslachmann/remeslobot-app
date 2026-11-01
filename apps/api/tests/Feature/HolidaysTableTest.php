<?php

use Illuminate\Support\Facades\DB;

it('tabulka svátků obsahuje roky 2026–2030 včetně Velikonoc', function () {
    $roky = DB::table('holidays')
        ->selectRaw('extract(year from date)::int as rok, count(*) as pocet')
        ->groupBy('rok')
        ->pluck('pocet', 'rok')
        ->all();

    foreach (range(2026, 2030) as $rok) {
        expect($roky[$rok] ?? 0)->toBe(13);
    }

    expect(DB::table('holidays')->where('date', '2027-03-26')->value('name'))->toBe('Velký pátek')
        ->and(DB::table('holidays')->where('date', '2027-03-29')->value('name'))->toBe('Velikonoční pondělí');
});
