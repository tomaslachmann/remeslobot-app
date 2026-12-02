<?php

namespace Tests\Support\Ci\Testing;

use Illuminate\Filesystem\Filesystem;

/** Dočasný strom `apps/api` pro testy výběru testů Integration (`AffectedIntegrationTests`). */
final readonly class FixtureTree
{
    private function __construct(public string $root) {}

    /** @param  array<string, string>  $files  cesta od kořene => obsah */
    public static function write(array $files): self
    {
        $tree = new self(sys_get_temp_dir().'/affected-'.bin2hex(random_bytes(8)));
        $tree->add($files);

        return $tree;
    }

    /** @param  array<string, string>  $files  cesta od kořene => obsah */
    public function add(array $files): void
    {
        foreach ($files as $path => $content) {
            (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$path));
            (new Filesystem)->put($this->root.'/'.$path, $content);
        }
    }

    public function delete(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
    }
}
