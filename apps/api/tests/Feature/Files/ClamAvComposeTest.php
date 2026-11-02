<?php

use Symfony\Component\Yaml\Yaml;

it('služba ClamAV v docker-compose má healthcheck a aktualizaci databáze virů', function () {
    $services = Yaml::parseFile(env('DOCKER_COMPOSE_YML', base_path('../../docker-compose.yml')))['services'];
    $clamav = $services['clamav'] ?? null;

    expect($clamav)->not->toBeNull()
        ->and(implode(' ', (array) $clamav['healthcheck']['test']))->toContain('clamdcheck.sh')->toContain('freshclam')
        ->and((int) $clamav['environment']['FRESHCLAM_CHECKS'])->toBeGreaterThan(0)
        ->and($clamav['volumes'])->toContain('clamav-db:/var/lib/clamav')
        // Výchozí adresa v konfiguraci míří na tuto službu; port 3310 zůstává jen uvnitř sítě compose.
        ->and(config('files.clamav.host'))->toBe('clamav')
        ->and($clamav)->not->toHaveKey('ports');
});
