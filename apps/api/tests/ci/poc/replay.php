<?php

/*
 * POC analýzy dopadu: přehraje změny posledních sloučených PR (`pr-changes.json`) a porovná výběr testů Integration
 * podle grafu (#1724) a podle mapy pokrytí. Argument: mapa pokrytí (JSON z `coverage-map.php`).
 */

use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\CoverageMap;
use Tests\Support\Ci\ImportGraph;

require __DIR__.'/../../../vendor/autoload.php';

$root = dirname(__DIR__, 3);
$graph = ImportGraph::scan($root);
$total = count($graph->integrationTests());
$selections = ['graf' => new AffectedIntegrationTests($graph), 'mapa' => new AffectedIntegrationTests($graph, CoverageMap::load($argv[1]))];
/** @var array<string, array<string, string>> $prs */
$prs = json_decode((string) file_get_contents(__DIR__.'/pr-changes.json'), true, flags: JSON_THROW_ON_ERROR);
$counts = array_fill_keys(array_keys($selections), []);
echo "PR      graf  mapa\n";
foreach ($prs as $pr => $lines) {
    $row = [];
    foreach ($selections as $name => $selection) {
        $tests = $selection->for(array_keys($lines), $lines);
        $counts[$name][] = $row[] = $tests === null ? $total : count($tests);
    }
    printf("#%-5s %5d %5d\n", $pr, ...$row);
}
foreach ($counts as $name => $values) {
    sort($values);
    printf("%s: průměr %.0f, medián %d, celá sada %d z %d PR, pod 100 testů %d (testů celkem %d)\n", $name, array_sum($values) / count($values), $values[intdiv(count($values), 2)], count(array_filter($values, fn (int $n) => $n === $total)), count($values), count(array_filter($values, fn (int $n) => $n < 100)), $total);
}
