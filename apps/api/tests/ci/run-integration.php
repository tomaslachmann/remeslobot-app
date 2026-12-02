<?php

/*
 * Testy Integration v CI (#834): vybere dotčené testy (na PR, jinak celou sadu) a pustí je po
 * částech. Vstup z prostředí: `BASE_SHA` a `HEAD_SHA` PR (bez nich celá sada), `SHARD_PORTS`
 * (porty Postgresů oddělené čárkou), `JUNIT_DIR` (kam zapsat výsledky).
 */

use Tests\Support\BoundedProcess;
use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ChangedLines;
use Tests\Support\Ci\ImportGraph;
use Tests\Support\Ci\IntegrationShards;

require __DIR__.'/../../vendor/autoload.php';

$root = dirname(__DIR__, 2);

/** @return list<string>|null testy k puštění; null znamená celou sadu */
$selection = function () use ($root): ?array {
    $base = getenv('BASE_SHA') ?: null;
    $head = getenv('HEAD_SHA') ?: null;
    if ($base === null || $head === null) {
        return null;
    }
    $names = new BoundedProcess(['git', 'diff', '--no-renames', '--name-only', '-z', "{$base}...{$head}", '--'], $root);
    // Změněné řádky pro soubory, které se přiřazují podle obsahu změny (service provider, routy, seznam výjimek).
    $lines = new BoundedProcess(['git', 'diff', '--no-renames', '--unified=0', '--no-color', "{$base}...{$head}", '--'], $root);
    if ($names->run() !== 0 || $lines->run() !== 0) {
        echo "::warning::Změny PR se nepodařilo zjistit, běží celá sada Integration.\n";

        return null;
    }
    $changed = array_values(array_filter(explode("\0", $names->getOutput())));
    $diff = ChangedLines::of($lines->getOutput());
    $selection = new AffectedIntegrationTests(ImportGraph::scan($root));
    // Jeden řádek na změněný soubor: pravidlo a počet testů, ať jde podvýběr auditovat.
    echo "Integration podle změněných souborů:\n";
    foreach ($selection->byFile($changed, $diff) as $path => ['rule' => $rule, 'tests' => $tests]) {
        echo "  {$path}: {$rule}, ".($tests === null ? 'celá sada' : count($tests).' testů')."\n";
    }

    return $selection->for($changed, $diff);
};

$tests = $selection();
echo $tests === null ? "Integration: celá sada.\n" : 'Integration: vybráno '.count($tests)." testovacích souborů:\n".implode("\n", $tests)."\n";

$ports = array_map(intval(...), explode(',', (string) getenv('SHARD_PORTS')));
exit((new IntegrationShards($ports, (string) getenv('JUNIT_DIR')))->run($tests));
