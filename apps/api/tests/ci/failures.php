<?php

/*
 * Přehled spadlých testů a asercí z výsledků JUnit pro automatický revert (#834) a tiket nočního
 * běhu (#2555). Pest zapíše výsledek až na konci, takže po zabitém nebo přerušeném procesu zůstane
 * soubor prázdný: jeho jméno jde do `unfinished` a výsledky ostatních procesů se neztratí.
 * Použití: php tests/ci/failures.php <složka s JUnit> > failures.json
 */

use Tests\Support\Ci\JunitReport;

require __DIR__.'/../../vendor/autoload.php';

$failures = [];
$unfinished = [];
foreach (glob(rtrim((string) ($argv[1] ?? ''), '/').'/*.xml') ?: [] as $path) {
    try {
        array_push($failures, ...JunitReport::read([$path])->failures());
    } catch (RuntimeException) {
        $unfinished[] = basename($path, '.xml');
    }
}
echo json_encode(['failures' => $failures, 'unfinished' => $unfinished], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
