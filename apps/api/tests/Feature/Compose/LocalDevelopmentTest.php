<?php

use Tests\Support\Compose\ComposeFile;

it('image API sdílí všechny checkouty: jméno nezávisí na projektu, tag je otisk Dockerfile', function () {
    $expected = 'remeslobot-api:'.substr((string) hash_file('sha256', base_path('Dockerfile')), 0, 12);
    $fromCode = array_filter(ComposeFile::services(), fn (array $service) => isset($service['build']));

    expect(array_keys($fromCode))->toContain('setup', 'api', 'test', 'events');
    foreach ($fromCode as $name => $service) {
        expect($service['image'])->toBe($expected, "{$name}: po změně apps/api/Dockerfile patří do docker-compose.yml tag {$expected}.");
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
