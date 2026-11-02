<?php

use App\Support\Queue\QueueWorkers;
use Symfony\Component\Yaml\Yaml;

/**
 * Služby z `docker-compose.yml` (v kontejneru připojený přes `DOCKER_COMPOSE_YML`).
 *
 * @return array<string, array<string, mixed>>
 */
function composeServices(): array
{
    $file = env('DOCKER_COMPOSE_YML', base_path('../../docker-compose.yml'));

    return Yaml::parseFile($file)['services'];
}

/** Doba v zápisu Compose (`210s`, `3m30s`) v sekundách. */
function composeSeconds(string $duration): int
{
    preg_match('/^(?:(\d+)m)?(?:(\d+)s)?$/', $duration, $parts) || throw new InvalidArgumentException("Neznámý zápis doby: {$duration}");

    return (int) ($parts[1] ?? 0) * 60 + (int) ($parts[2] ?? 0);
}

it('každá fronta z konfigurace má v docker-compose svůj worker', function () {
    $services = composeServices();
    $workers = app(QueueWorkers::class);

    foreach ($workers->queues() as $queue) {
        $service = $services["worker-{$queue}"] ?? null;

        expect($service)->not->toBeNull("Chybí služba worker-{$queue}.")
            ->and($service['command'])->toBe("php artisan workers:run {$queue}")
            ->and(composeSeconds($service['stop_grace_period']))->toBeGreaterThanOrEqual(
                $workers->retryAfter(),
                "worker-{$queue}: stop_grace_period musí počkat, až rozpracovaný job doběhne.",
            );
    }
    expect(array_filter(array_keys($services), fn (string $name) => str_starts_with($name, 'worker-')))
        ->toHaveCount(count($workers->queues()), 'Každý worker v docker-compose musí mít frontu v config/queue.php.');
});
