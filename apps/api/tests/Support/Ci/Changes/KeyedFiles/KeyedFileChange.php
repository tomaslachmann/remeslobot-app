<?php

namespace Tests\Support\Ci\Changes\KeyedFiles;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Konfigurace a překlady: soubor `x.php` čte kód klíčem `x.…` (`config('x.key')`, `__('x.key')`). Soubor, na jehož
 * klíče kód aplikace ani testů neodkazuje, čte framework (`database`, `validation`): celá sada.
 */
final class KeyedFileChange implements ChangeRule
{
    public function covers(string $path): bool
    {
        return preg_match('#^'.preg_quote(self::API, '#').'(?:config/[^/]+|lang/[^/]+/[^/]+)\.php$#', $path) === 1;
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        $name = basename($path, '.php');
        $readers = $graph->withString(fn (string $string) => str_starts_with($string, $name.'.'));

        return $readers === [] ? null : $readers;
    }
}
