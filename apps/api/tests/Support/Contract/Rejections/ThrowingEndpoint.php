<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Rejection;

/** Odmítnutí vyhozené přímo v kontroleru. */
final class ThrowingEndpoint
{
    /** @throws Rejection */
    public function __invoke(): void
    {
        throw new Rejection('direct_rejected', 'Odmítnutí přímo v kontroleru.');
    }
}
