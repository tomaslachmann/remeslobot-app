<?php

use Illuminate\Support\Facades\Artisan;

/* Dočasná sonda (#1038 část 3): kde se export kontraktu liší od commitnutého. Před sloučením se smaže. */

it('sonda: export kontraktu odpovídá commitnutému', function () {
    $path = sys_get_temp_dir().'/openapi-probe.json';
    Artisan::call('scramble:export', ['--path' => $path]);
    $exported = json_decode((string) file_get_contents($path), true);
    $committed = json_decode((string) file_get_contents(base_path('../../packages/contracts/openapi.json')), true);
    $pick = fn (array $d) => [
        'room' => $d['components']['schemas']['RoomResource'] ?? null,
        'open' => $d['components']['schemas']['OpenProposalBase']['properties']['customer'] ?? null,
        'step' => $d['components']['schemas']['DrawerStepResource']['properties']['customer'] ?? null,
    ];

    expect(json_encode($pick($exported), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))->toBe(json_encode($pick($committed), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
        ->and(array_keys(array_diff_key($exported['components']['schemas'], $committed['components']['schemas'])))->toBe([])
        ->and(md5(json_encode($exported)))->toBe(md5(json_encode($committed)));
});
