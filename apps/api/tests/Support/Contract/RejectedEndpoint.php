<?php

namespace Tests\Support\Contract;

use App\Domain\Actions\Rejection;

final class RejectedEndpoint
{
    public function __invoke(): void
    {
        throw new Rejection('example_rejected', 'Příklad odmítnutí.');
    }
}
