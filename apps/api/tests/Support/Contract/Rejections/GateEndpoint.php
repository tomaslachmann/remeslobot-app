<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Rejection;

/** Odmítnutí z varianty, kterou kontroler zná jen přes rozhraní. */
final class GateEndpoint
{
    /** @throws Rejection */
    public function __invoke(Gate $gate): void
    {
        $gate->check();
    }
}
