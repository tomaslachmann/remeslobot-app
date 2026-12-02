<?php

namespace Tests\Support\Ci\Changes\DataBesideCode;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Data v `app` (pokyny režimu, šablony): kód ve stejné složce a kód, který soubor jmenuje. Když ho nečte nic, co
 * by šlo najít, celá sada.
 */
final class DataBesideCodeChange implements ChangeRule
{
    public function covers(string $path): bool
    {
        return str_starts_with($path, self::API.'app/') && ! str_ends_with($path, '.php');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        $relative = substr($path, strlen(self::API));
        $name = basename($path);
        $readers = array_values(array_unique([...$graph->phpIn(dirname($relative)), ...$graph->withString(fn (string $string) => str_contains($string, $name))]));

        return $readers === [] ? null : $readers;
    }
}
