<?php

/*
 * Jádro stavového automatu musí být data, ne větvení podle stavu (ADR 0014): přechody
 * drží tabulka v `JobStatusPolicy` a metody se stavu jen ptají.
 */

test('jádro stavového automatu se nevětví podle stavu', function () {
    $source = (string) file_get_contents(app_path('Domain/Jobs/JobStatusPolicy.php'));

    expect(preg_match('/\b(match|switch)\s*\(/', $source))->toBe(0)
        ->and(preg_match('/(===|!==|==|!=)\s*JobStatus::|JobStatus::\w+\s*(===|!==|==|!=)/', $source))->toBe(0);
});
