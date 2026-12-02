<?php

namespace Tests\Support\Ci\Changes\BlindFakeExceptions;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/** Seznam výjimek slepého fake (#1661): změna řádku se týká jen testu, který jmenuje. */
final class BlindFakeExceptionsChange implements ChangeRule
{
    private const string FILE = self::API.'tests/blind-fake-exceptions.json';

    public function covers(string $path): bool
    {
        return $path === self::FILE;
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        if ($lines === null) {
            return null;
        }
        preg_match_all('#tests/Integration/[\w/]+Test\.php#', $lines, $tests);

        return array_values(array_unique($tests[0]));
    }
}
