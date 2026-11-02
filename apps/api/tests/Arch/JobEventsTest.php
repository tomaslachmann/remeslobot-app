<?php

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Jobs\Events\BelongsToJob;
use Tests\Support\Arch\PhpFiles;

/*
 * Každá událost zakázky nese typovanou vazbu `job_id` (ADR 0038). Trait `BelongsToJob`
 * dodá `links()`, ale log ji zapíše jen u třídy s rozhraním `LinksAggregates`; bez něj by
 * vazba potichu chyběla.
 */

test('každá událost zakázky deklaruje vazbu job_id přes LinksAggregates', function () {
    $violations = [];
    $checked = 0;

    foreach (PhpFiles::classesUnder('app') as $class) {
        if (! class_exists($class)) {
            continue;
        }
        $reflection = new ReflectionClass($class);
        $usesTrait = in_array(BelongsToJob::class, $reflection->getTraitNames(), true);
        $isJobEvent = $reflection->implementsInterface(EventType::class) && str_starts_with($class, 'App\Domain\Jobs\Events\\');

        if (! $usesTrait && ! $isJobEvent) {
            continue;
        }
        $checked++;

        if (! $usesTrait || ! $reflection->implementsInterface(LinksAggregates::class)) {
            $violations[] = $class;
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(4)
        ->and($violations)->toBe([]);
});
