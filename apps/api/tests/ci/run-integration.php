<?php

/*
 * Testy Integration v CI (#834): vybere testy a pustí je po částech. S `TEST_SCOPE=changed` (PR a
 * push do main, rozhodnutí zakladatele 2. 12. 2026) jen testové soubory ze seznamu
 * `CHANGED_TESTS_FILE`, tedy ty, které změna přidala nebo upravila. Jinak dotčené testy podle
 * `BASE_SHA` a `HEAD_SHA` a bez nich celá sada. `INTEGRATION_GROUP` (třeba `2/8`) pustí jen jednu
 * skupinu celé sady: noční běh ji dělí na víc runnerů (#2555). Další vstup: `SHARD_PORTS` (porty
 * Postgresů oddělené čárkou), `JUNIT_DIR` (kam zapsat výsledky).
 */

use Tests\Support\BoundedProcess;
use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ImportGraph;
use Tests\Support\Ci\IntegrationGroup;
use Tests\Support\Ci\IntegrationShards;

require __DIR__.'/../../vendor/autoload.php';

$root = dirname(__DIR__, 2);

/** @return list<string>|null testy k puštění; null znamená celou sadu */
$selection = function () use ($root): ?array {
    $group = getenv('INTEGRATION_GROUP');
    if ($group !== false) {
        return IntegrationGroup::files($root, $group);
    }

    $changed = getenv('CHANGED_TESTS_FILE') ?: null;
    if (getenv('TEST_SCOPE') === 'changed' && $changed !== null && is_file($changed)) {
        return array_values(array_filter(
            file($changed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
            fn (string $path): bool => str_starts_with($path, 'tests/Integration/'),
        ));
    }

    $base = getenv('BASE_SHA') ?: null;
    $head = getenv('HEAD_SHA') ?: null;
    if ($base === null || $head === null) {
        return null;
    }
    $diff = new BoundedProcess(['git', 'diff', '--no-renames', '--name-only', '-z', "{$base}...{$head}", '--'], $root);
    if ($diff->run() !== 0) {
        echo "::warning::Změny PR se nepodařilo zjistit, běží celá sada Integration.\n";

        return null;
    }

    return (new AffectedIntegrationTests(ImportGraph::scan($root)))->for(array_values(array_filter(explode("\0", $diff->getOutput()))));
};

$tests = $selection();
echo $tests === null ? "Integration: celá sada.\n" : 'Integration: vybráno '.count($tests)." testovacích souborů:\n".implode("\n", $tests)."\n";

$ports = array_map(intval(...), explode(',', (string) getenv('SHARD_PORTS')));
exit((new IntegrationShards($ports, (string) getenv('JUNIT_DIR')))->run($tests));
