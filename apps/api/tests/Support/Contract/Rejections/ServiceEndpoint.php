<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Rejection;

/** Odmítnutí z volané konkrétní třídy. */
final class ServiceEndpoint
{
    /** @throws Rejection */
    public function __invoke(RejectingService $service): void
    {
        $service->check();
    }
}
