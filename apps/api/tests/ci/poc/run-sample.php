<?php

/*
 * POC analýzy dopadu: pustí po částech testy, které mapa pokrytí vybere pro změny PR `$argv[2]` z `pr-changes.json`,
 * a změří dobu. Argumenty: mapa pokrytí, číslo PR. Prostředí jako `run-integration.php` (`SHARD_PORTS`, `JUNIT_DIR`).
 */

use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\CoverageMap;
use Tests\Support\Ci\ImportGraph;
use Tests\Support\Ci\IntegrationShards;

require __DIR__.'/../../../vendor/autoload.php';

$root = dirname(__DIR__, 3);
/** @var array<string, array<string, string>> $prs */
$prs = json_decode((string) file_get_contents(__DIR__.'/pr-changes.json'), true, flags: JSON_THROW_ON_ERROR);
$lines = $prs[$argv[2]];
$tests = (new AffectedIntegrationTests(ImportGraph::scan($root), CoverageMap::load($argv[1])))->for(array_keys($lines), $lines);
echo 'PR #'.$argv[2].': '.($tests === null ? 'celá sada' : count($tests).' testů')."\n";
$started = microtime(true);
$code = (new IntegrationShards(array_map(intval(...), explode(',', (string) getenv('SHARD_PORTS'))), (string) getenv('JUNIT_DIR')))->run($tests);
printf("Doba výběru PR #%s: %.1f min\n", $argv[2], (microtime(true) - $started) / 60);
exit($code);
