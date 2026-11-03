<?php

namespace Tests\Support\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;

final class UndecidedRetention implements RetentionClass
{
    public function name(): string
    {
        return 'undecided';
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
