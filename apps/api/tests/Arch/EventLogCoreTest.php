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
    'vlastnost aggregateType' => ['$event->aggregateType === "job"'],
    'řetěz metod' => ['$this->types->get($type)->aggregate() === "job"'],
    'řetěz vlastností' => ['$this->event->aggregate() === "job"'],
    'nullsafe' => ['$event?->aggregate() === "job"'],
    'indexace aggregateType' => ['$map[$event->aggregateType]'],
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

it('nehlásí běžnou validaci a jiná podobná jména vlastností', function (string $code) {
    expect(EventLogCore::hasForbiddenBranch('<?php '.$code))->toBeFalse();
})->with([
    'prázdný řetězec' => ['$event->name() === ""'],
    'prázdný řetězec opačně' => ["'' === \$event->aggregateType"],
    'typeName' => ['$event->typeName === "job"'],
    'aggregateId' => ['$event->aggregateId === "job"'],
    'prostá vlastnost name' => ['$event->name === "job"'],
    'type_id' => ['$event->type_id === "job"'],
]);

it('odstraní komentáře a ponechá řetězce s lomítky a mřížkou', function () {
    $code = <<<'PHP'
        <?php
        $url = 'https://example.cz/#cast'; # komentář
        // řádkový komentář
        /* blokový komentář */
        /** dokumentační komentář */
        PHP;
    $clean = PhpFiles::withoutComments($code);
    expect($clean)->toContain("'https://example.cz/#cast'")
        ->not->toContain('# komentář', 'řádkový komentář', 'blokový komentář', 'dokumentační komentář');
});
