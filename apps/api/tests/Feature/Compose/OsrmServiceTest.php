<?php

use Tests\Support\Compose\ComposeFile;

/*
 * Mapová data se stahují a staví jen na vyžádání: běžný start, `setup`, testy ani CI na ně nesmí
 * čekat.
 */

it('OSRM a stavění grafu běží jen v profilu routing a sdílejí svazek s daty', function () {
    $services = ComposeFile::services();

    expect($services['osrm']['profiles'])->toBe(['routing'])
        ->and($services['osrm-graph']['profiles'])->toBe(['routing'])
        ->and($services['osrm']['volumes'])->toBe(['osrm-data:/data'])
        ->and($services['osrm-graph']['volumes'])->toBe(['osrm-data:/data'])
        ->and(ComposeFile::parse()['volumes'])->toHaveKey('osrm-data');
});

it('žádná služba mimo profil routing na OSRM nečeká', function () {
    $others = array_diff_key(ComposeFile::services(), ['osrm' => true, 'osrm-graph' => true]);

    foreach ($others as $service) {
        expect(array_keys($service['depends_on'] ?? []))->not->toContain('osrm', 'osrm-graph');
    }
});

it('port OSRM zůstává jen v síti compose', function () {
    expect(ComposeFile::services()['osrm'])->not->toHaveKey('ports');
});

it('server čeká na hotový graf a běží nad ním algoritmem MLD', function () {
    $osrm = ComposeFile::services()['osrm'];

    expect($osrm['depends_on'])->toBe(['osrm-graph' => ['condition' => 'service_completed_successfully']])
        ->and($osrm['command'])->toBe(['osrm-routed', '--algorithm', 'mld', '/data/czech-republic-latest.osrm']);
});

it('oba obrazy OSRM jsou stejné a verzi základního obrazu dostávají jako build argument', function () {
    $services = ComposeFile::services();
    $version = $services['osrm']['build']['args']['OSRM_VERSION'];

    expect($version)->toMatch('/^v\d+\.\d+\.\d+/')
        ->and($services['osrm-graph']['build'])->toBe($services['osrm']['build'])
        ->and($services['osrm']['image'])->toBe("remeslobot-osrm:{$version}")
        ->and($services['osrm-graph']['image'])->toBe("remeslobot-osrm:{$version}");
});

it('server nezapisuje přístupový log, protože by v něm byly polohy zákazníků', function () {
    expect(ComposeFile::services()['osrm']['environment'])->toBe(['DISABLE_ACCESS_LOGGING' => '1']);
});
