<?php

namespace Tests\Support\Ci;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Závislosti souborů `app` a `tests` podle odkazů v kódu (#834). Cesty jsou relativní k `$root`.
 */
final class ImportGraph
{
    /** @var array<string, list<string>> soubor => soubory, na které přímo odkazuje */
    private array $edges = [];

    /** @param  list<string>  $paths */
    private function __construct(string $root, array $paths)
    {
        $references = $classes = [];
        foreach ($paths as $path) {
            $found = PhpReferences::of((string) file_get_contents($root.'/'.$path));
            $references[$path] = $found->references;
            foreach ($found->declared as $class) {
                $classes[$class] = $path;
            }
        }
        foreach ($references as $path => $names) {
            $this->edges[$path] = array_values(array_unique(array_filter(
                array_map(fn (string $name) => $classes[$name] ?? null, $names),
                fn (?string $target) => $target !== null && $target !== $path,
            )));
        }
    }

    public static function scan(string $root): self
    {
        $paths = [];
        foreach (['app', 'tests'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS));
            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $paths[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        return new self($root, $paths);
    }

    /** @return list<string> všechny testy Integration */
    public function integrationTests(): array
    {
        return array_values(array_filter(
            array_keys($this->edges),
            fn (string $path) => str_starts_with($path, 'tests/Integration/') && str_ends_with($path, 'Test.php'),
        ));
    }

    /**
     * Na čem test závisí: soubory `tests` přes libovolně dlouhou cestu a kód aplikace, na který
     * z nich vede přímý odkaz. Celá uzávěra přes `app` by vybrala skoro všechny testy.
     *
     * @return list<string>
     */
    public function reach(string $test): array
    {
        $seen = [$test => true];
        $pending = [$test];
        while (($path = array_pop($pending)) !== null) {
            foreach ($this->edges[$path] ?? [] as $target) {
                if (isset($seen[$target])) {
                    continue;
                }
                $seen[$target] = true;
                if (str_starts_with($target, 'tests/')) {
                    $pending[] = $target;
                }
            }
        }

        return array_keys($seen);
    }
}
