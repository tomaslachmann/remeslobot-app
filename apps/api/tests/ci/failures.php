<?php

/*
 * Přehled spadlých testů a asercí z výsledků JUnit pro automatický revert (#834).
 * Použití: php tests/ci/failures.php <složka s JUnit> > failures.json
 */

use Tests\Support\Ci\JunitReport;

require __DIR__.'/../../vendor/autoload.php';

$paths = glob(rtrim((string) ($argv[1] ?? ''), '/').'/*.xml') ?: [];
echo json_encode(['failures' => $paths === [] ? [] : JunitReport::read($paths)->failures()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
