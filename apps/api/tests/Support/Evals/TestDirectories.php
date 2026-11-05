<?php

namespace Tests\Support\Evals;

use Illuminate\Support\Str;

/**
 * Unikátní dočasná složka testu: `uniqid()` mezi paralelními procesy koliduje (#518).
 */
final class TestDirectories
{
    public static function unique(string $prefix): string
    {
        return storage_path('framework/testing/'.$prefix.'-'.Str::uuid7());
    }
}
