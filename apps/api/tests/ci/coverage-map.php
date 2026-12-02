<?php

/*
 * POC analýzy dopadu: z pokrytí částí Integration (`COVERAGE_DIR`, soubory `integration-*.cov` z `--coverage-php`)
 * postaví mapu soubor aplikace => testy, které ho spustily ({@see CoverageMap}). Argumenty: složka s pokrytím
 * a cílový JSON.
 */

use SebastianBergmann\CodeCoverage\CodeCoverage;
use Tests\Support\Ci\CoverageMap;

require __DIR__.'/../../vendor/autoload.php';

[, $directory, $target] = $argv;
$root = dirname(__DIR__, 2);
$files = [];
foreach (glob($directory.'/integration-*.cov') ?: [] as $part) {
    $coverage = include $part;
    if (! $coverage instanceof CodeCoverage) {
        throw new RuntimeException("{$part} není pokrytí PHPUnitu.");
    }
    foreach (CoverageMap::fromCoverage($coverage->getData()->lineCoverage(), $root) as $file => $tests) {
        $files[$file] = array_values(array_unique([...$files[$file] ?? [], ...$tests]));
    }
    unset($coverage);
    gc_collect_cycles();
}
ksort($files);
file_put_contents($target, json_encode(['sha' => trim((string) shell_exec('git rev-parse HEAD')), 'files' => $files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
printf("Mapa: %d souborů aplikace, %d testů, %.1f MB.\n", count($files), count(array_unique(array_merge(...array_values($files ?: [[]])))), filesize($target) / 1e6);
