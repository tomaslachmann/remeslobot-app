<?php

namespace Tests\Support\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;

final class TestRetention implements RetentionClass
{
    public function name(): string
    {
        return 'communication';
    }

    public function mayDelete(string $fileId): bool
    {
        return true;
    }
}
