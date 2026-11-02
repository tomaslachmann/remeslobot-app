<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Jádro stavového automatu musí být data, ne větvení podle stavu (ADR 0014): přechody
 * drží tabulka v `JobStatusPolicy` a metody se stavu jen ptají. Hlídá se celý modul
 * kromě samotného výčtu stavů.
 */

test('jádro stavového automatu se nevětví podle stavu', function () {
    $files = array_filter(
        PhpFiles::under('app/Domain/Jobs'),
        fn (string $path) => $path !== 'app/Domain/Jobs/JobStatus.php',
        ARRAY_FILTER_USE_KEY,
    );
    $violations = [];

    foreach ($files as $path => $code) {
        $branch = preg_match('/\b(match|switch)\s*\(/', $code) === 1;
        $comparison = preg_match('/(===|!==|==|!=)\s*JobStatus::|JobStatus::\w+\s*(===|!==|==|!=)/', $code) === 1;

        if ($branch || $comparison) {
            $violations[] = $path;
        }
    }

    expect($files)->toHaveKey('app/Domain/Jobs/Internal/JobRecords.php')
        ->and($violations)->toBe([]);
});
