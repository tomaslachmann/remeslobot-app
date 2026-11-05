<?php

declare(strict_types=1);

namespace Tests\Support\Evals;

use Illuminate\Support\Str;

final class TestDirectories
{
    public static function unique(string $prefix): string
    {
        return storage_path(
            'framework/testing/' . $prefix . '-' . Str::uuid7()
        );
    }
}
