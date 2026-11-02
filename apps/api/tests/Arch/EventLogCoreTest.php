<?php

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
    $subject = '(\$\w+->(aggregate|name)\(\)|\$\w+->(aggregate_type|type)\b)';
    $patterns = [
        "~{$subject}\s*[!=]==?\s*['\"]~",
        "~['\"]\s*[!=]==?\s*{$subject}~",
        "~(match|switch)\s*\(\s*{$subject}~",
        "~in_array\(\s*{$subject}~",
    ];
    $violations = [];

    foreach (PhpFiles::under('app/Domain/Events') as $path => $code) {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $code) === 1) {
                $violations[] = $path;
            }
        }
    }

    expect(array_values(array_unique($violations)))->toBe([]);
});
