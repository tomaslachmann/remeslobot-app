<?php

namespace Tests\Support\Ci\Changes\OutsideApi;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/** Změna mimo API (mobil, dokumentace, skripty), která prostředí testů nemění: žádný test Integration. */
final class OutsideApiChange implements ChangeRule
{
    public function covers(string $path): bool
    {
        return ! str_starts_with($path, self::API);
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): array
    {
        return [];
    }
}
