<?php

namespace App\Http\OpenApi\Rejections\Statuses;

use App\Http\OpenApi\Rejections\RejectionSchemas;
use App\Http\OpenApi\Rejections\RejectionStatus;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\RouteInfo;

/**
 * 409: zastaralá verze (`conflict`) nebo identita či zařízení jiného účtu. Vzniká jen
 * z vrácené odpovědi (`ActionFailure`, `SignInError`), kterou Scramble odvodí sám.
 */
final class Conflict implements RejectionStatus
{
    public function code(): int
    {
        return 409;
    }

    public function rejects(RouteInfo $route): bool
    {
        return false;
    }

    public function respond(Response $merged, RejectionSchemas $schemas): Response
    {
        return $merged;
    }
}
