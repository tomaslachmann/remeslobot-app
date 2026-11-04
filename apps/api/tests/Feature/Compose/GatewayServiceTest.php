<?php

use Tests\Support\Compose\ComposeFile;

/*
 * Gateway v docker-compose (#219, rozhodnutí manažera C): veřejný port pro simulátor, interní
 * relé jen v síti compose, healthcheck `/health`. Tajemství relé jde jen z `.env`, nikdy natvrdo.
 */

it('gateway publikuje jen veřejný port, healthcheck volá /health a API zná včetně /api', function () {
    $gateway = ComposeFile::services()['gateway'];

    expect($gateway['ports'])->toBe(['8080:8080'])
        ->and($gateway['environment']['PORT'])->toBe('8080')
        ->and($gateway['environment']['INTERNAL_PORT'])->toBe('8081')
        ->and($gateway['environment']['API_URL'])->toBe('http://api:8000/api')
        ->and(implode(' ', $gateway['healthcheck']['test']))->toContain('http://localhost:8080/health');
});

it('API, workery a events mluví s interním portem gateway; tajemství je všude jen z .env', function () {
    $services = ComposeFile::services();
    $clients = array_filter($services, fn (array $service, string $name) => $name === 'api' || $name === 'events' || str_starts_with($name, 'worker-'), ARRAY_FILTER_USE_BOTH);

    expect(array_keys($clients))->toContain('api', 'events', 'worker-assistant');
    foreach ($clients as $name => $service) {
        expect($service['environment']['GATEWAY_URL'] ?? null)->toBe('${GATEWAY_RELAY_SECRET:+http://gateway:8081}', $name)
            ->and($service['environment']['GATEWAY_RELAY_SECRET'] ?? null)->toBe('${GATEWAY_RELAY_SECRET:-}', $name);
    }
    expect($services['gateway']['environment']['GATEWAY_RELAY_SECRET'])->toBe('${GATEWAY_RELAY_SECRET:-}');
});

it('testy a evaly gateway neznají: stream je v nich vypnutý', function () {
    $services = ComposeFile::services();

    foreach (['test', 'evals', 'setup'] as $name) {
        expect($services[$name]['environment'])->not->toHaveKey('GATEWAY_URL', $name);
    }
});
