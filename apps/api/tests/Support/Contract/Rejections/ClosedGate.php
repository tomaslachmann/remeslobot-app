<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Rejection;

final class ClosedGate implements Gate
{
    public function check(): void
    {
        throw new Rejection('gate_rejected', 'Odmítnutí z varianty za rozhraním.');
    }
}
