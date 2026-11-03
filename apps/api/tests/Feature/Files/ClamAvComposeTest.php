<?php

use App\Domain\Files\Content\ContentPolicy;
use Symfony\Component\Yaml\Yaml;

/** @return array<string, array<string, mixed>> */
function clamavServices(): array
{
    return Yaml::parseFile(env('DOCKER_COMPOSE_YML', base_path('../../docker-compose.yml')))['services'];
}

/** Výchozí hodnota z `${PROMĚNNÁ:-hodnota}` v compose, ve velikosti ClamAV (`210M`) v bajtech. */
function clamavBytes(string $value): int
{
    preg_match('/:-(\d+)([KM]?)\}$/', $value, $match) || throw new RuntimeException("Neznámý zápis velikosti: {$value}");

    return (int) $match[1] * ['' => 1, 'K' => 1024, 'M' => 1024 ** 2][$match[2]];
}

it('ClamAV běží na arm64 i x86, má healthcheck a hlásí obsah nad limity místo „čistý“', function () {
    $clamav = clamavServices()['clamav'];

    expect($clamav['image'])->toStartWith('clamav/clamav-debian:')
        ->and($clamav['healthcheck']['test'])->toContain('clamdcheck.sh')
        ->and($clamav['environment']['CLAMD_CONF_AlertExceedsMax'])->toBe('yes')
        ->and($clamav['environment']['CLAMD_CONF_ConcurrentDatabaseReload'])->toBe('no')
        ->and($clamav['environment']['CLAMAV_NO_FRESHCLAMD'])->toBe('true')
        ->and($clamav)->not->toHaveKey('ports');
});

it('limity kontroly pokryjí největší povolený upload z #146', function () {
    $env = clamavServices()['clamav']['environment'];

    foreach (['CLAMD_CONF_StreamMaxLength', 'CLAMD_CONF_MaxFileSize', 'CLAMD_CONF_MaxScanSize'] as $limit) {
        expect(clamavBytes($env[$limit]))->toBeGreaterThanOrEqual(ContentPolicy::largestUpload(), "{$limit} nepokryje největší upload.");
    }
    expect(clamavBytes($env['CLAMD_CONF_MaxScanSize']))->toBeGreaterThanOrEqual(clamavBytes($env['CLAMD_CONF_MaxFileSize']));
});

it('databázi virů aktualizuje jen služba v okně údržby, které sdílí s aplikací', function () {
    $update = clamavServices()['clamav-update'];

    expect($update['command'])->toBe(['/docker/clamav/update-in-window.sh'])
        ->and($update['environment']['FILES_MAINTENANCE_START'])->toBe('${FILES_MAINTENANCE_START:-'.config('files.maintenance.start').'}')
        ->and($update['environment']['TZ'])->toBe('${FILES_MAINTENANCE_TIMEZONE:-'.config('files.maintenance.timezone').'}')
        ->and($update['healthcheck']['test'][1])->toContain('daily.c')
        ->and($update['volumes'])->toContain('clamav-db:/var/lib/clamav')
        ->and(config('files.clamav.host'))->toBe('clamav');
});
