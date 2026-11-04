<?php

use Tests\Support\Compose\ComposeFile;

it('image API sdílí všechny checkouty: jméno nezávisí na projektu, tag i kontrola buildu jsou otisk Dockerfile', function () {
    $fingerprint = substr((string) hash_file('sha256', base_path('Dockerfile')), 0, 12);
    // Služby z kódu API; gateway má vlastní image (apps/gateway/Dockerfile).
    $fromCode = array_filter(ComposeFile::services(), fn (array $service) => ($service['build']['context'] ?? null) === './apps/api');

    expect(array_keys($fromCode))->toContain('setup', 'api', 'test', 'events');
    foreach ($fromCode as $name => $service) {
        $hint = "{$name}: po změně apps/api/Dockerfile patří do docker-compose.yml tag image i DOCKERFILE_SHA256 {$fingerprint}.";
        expect($service['image'])->toBe("remeslobot-api:{$fingerprint}", $hint)
            ->and($service['build']['args']['DOCKERFILE_SHA256'])->toBe($fingerprint, $hint);
    }
});

it('služba test čeká jen na Postgres, nepouští setup a docker compose up ji nespouští', function () {
    $test = ComposeFile::services()['test'];

    expect($test['depends_on'])->toBe(['postgres' => ['condition' => 'service_healthy']])
        ->and($test['profiles'])->toBe(['test'])
        ->and($test)->not->toHaveKey('command');
});

it('cache Composeru je jedna pro všechny projekty a docker compose down -v ji nesmaže', function () {
    $compose = ComposeFile::parse();

    expect($compose['volumes']['composer-cache'])->toBe(['external' => true, 'name' => 'remeslobot-composer-cache'])
        ->and($compose['services']['setup']['volumes'])->toContain('composer-cache:/composer-cache')
        ->and($compose['services']['setup']['environment']['COMPOSER_CACHE_DIR'])->toBe('/composer-cache');
});
