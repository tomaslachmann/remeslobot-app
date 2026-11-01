<?php

use App\Support\Time\CzechHolidays;

it('zná Velikonoce v letech 2026–2030', function (int $rok, string $patek, string $pondeli) {
    $svatky = CzechHolidays::forYear($rok);

    expect($svatky[$patek])->toBe('Velký pátek')
        ->and($svatky[$pondeli])->toBe('Velikonoční pondělí')
        ->and($svatky)->toHaveCount(13);
})->with([
    [2026, '2026-04-03', '2026-04-06'],
    [2027, '2027-03-26', '2027-03-29'],
    [2028, '2028-04-14', '2028-04-17'],
    [2029, '2029-03-30', '2029-04-02'],
    [2030, '2030-04-19', '2030-04-22'],
]);

it('obsahuje pevné svátky', function () {
    $svatky = CzechHolidays::forYear(2026);

    foreach (['01-01', '05-01', '05-08', '07-05', '07-06', '09-28', '10-28', '11-17', '12-24', '12-25', '12-26'] as $den) {
        expect($svatky)->toHaveKey("2026-{$den}");
    }
});
