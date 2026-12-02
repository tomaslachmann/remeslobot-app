<?php

namespace Tests\Support\Ci\Changes\ReferencedData;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Data mimo kód (`resources`, `tests/Fixtures`): kód, který jmenuje soubor nebo jeho složku pod kořenem dat
 * (`resources/typst/…` → `typst`) jako celý kus cesty (`views` netrefí `reviews`). Když nic, celá sada.
 */
final class ReferencedDataChange implements ChangeRule
{
    private const array ROOTS = [self::API.'resources/', self::API.'tests/Fixtures/'];

    public function covers(string $path): bool
    {
        return array_any(self::ROOTS, fn (string $root) => str_starts_with($path, $root));
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        $inside = substr($path, strlen(self::API));
        foreach (self::ROOTS as $root) {
            $inside = str_starts_with($path, $root) ? substr($path, strlen($root)) : $inside;
        }
        $names = array_unique([basename($path), explode('/', $inside)[0]]);
        $readers = $graph->withString(fn (string $string) => array_intersect($names, explode('/', $string)) !== []);

        return $readers === [] ? null : $readers;
    }
}
