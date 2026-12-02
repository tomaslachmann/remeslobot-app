<?php

namespace Tests\Support\Ci\Changes\Evals;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/** Případy evalů čte příkaz evalů ze složky, ne odkazem: testy evalů. */
final class EvalsChange implements ChangeRule
{
    private const string EVALS = self::API.'evals/';

    private const string TESTS = 'tests/Integration/Evals/';

    public function covers(string $path): bool
    {
        return str_starts_with($path, self::EVALS);
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): array
    {
        return array_values(array_filter($graph->integrationTests(), fn (string $test) => str_starts_with($test, self::TESTS)));
    }
}
