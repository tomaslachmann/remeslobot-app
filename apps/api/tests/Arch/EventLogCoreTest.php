<?php

use Tests\Support\Arch\EventLogCore;
use Tests\Support\Arch\PhpFiles;

/*
 * Jádro logu událostí nezná moduly, které ho používají (ADR 0035, 0038): typovanou vazbu
 * (`job_id`…) deklaruje typ události přes `LinksAggregates` a log se podle druhu agregátu
 * ani jména události nevětví.
 */

$otherModules = array_values(array_filter(
    array_map('basename', glob(__DIR__.'/../../app/Domain/*', GLOB_ONLYDIR) ?: []),
    fn (string $module) => $module !== 'Events',
));

arch('jádro logu událostí nepoužívá jiné doménové moduly')
    ->expect('App\Domain\Events')
    ->not->toUse(array_map(fn (string $module) => "App\\Domain\\{$module}", $otherModules));

test('jádro logu událostí neporovnává druh agregátu ani jméno události s literálem', function () {
    $violations = [];
    foreach (PhpFiles::under('app/Domain/Events') as $path => $code) {
        if (EventLogCore::hasForbiddenBranch($code)) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('zachytí větvení jádra podle druhu agregátu nebo události', function (string $code) {
    expect(EventLogCore::hasForbiddenBranch('<?php '.$code))->toBeTrue();
})->with([
    'porovnání' => ['$event->aggregate() === "job"'],
    'opačné porovnání' => ['"job" !== $event->aggregate()'],
    'jméno události' => ['$event->name() == "job.created"'],
    'sloupec typu' => ['$event->aggregate_type === "job"'],
    'match' => ['match ($event->aggregate()) { "job" => 1, default => 2 }'],
    'switch' => ['switch ($event->type) { case "job": break; }'],
    'in_array' => ['in_array($event->name(), ["a"], true)'],
    'indexace tabulky' => ['$table[$event->aggregate()]'],
    'přímá tabulka' => ['["job" => 1][$event->aggregate()]'],
    'array_key_exists' => ['array_key_exists($event->aggregate(), $table)'],
]);

it('nepovažuje citaci zakázaného tvaru v komentáři za větvení', function () {
    $code = <<<'PHP'
        <?php
        // $event->aggregate() === 'job'
        /* array_key_exists($event->name(), $table) */
        /** ['job' => 1][$event->aggregate()] */
        $type = $event->aggregate();
        PHP;

    expect(EventLogCore::hasForbiddenBranch($code))->toBeFalse();
});
