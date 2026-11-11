<?php

namespace App\Http\OpenApi\Rejections\Statuses;

use App\Domain\Actions\Rejection;
use App\Http\Middleware\Rejections\MiddlewareRejections;
use App\Http\OpenApi\Rejections\RejectionSchemas;
use App\Http\OpenApi\Rejections\RejectionStatus;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\Type;

/**
 * 422: neplatný vstup (validace) nebo odmítnutí s kódem. Výjimku `Rejection` převede na 422
 * handler v `bootstrap/app.php`. Scramble ji zná z `throw` v kontroleru a z `@throws` volaných
 * metod; že `@throws` celou cestou nechybí, hlídá PHPStan (kontrolovaná výjimka). Odmítnutí
 * z middleware routy ({@see MiddlewareRejections}) řekne middleware samo (#920).
 */
final class UnprocessableContent implements RejectionStatus
{
    public function code(): int
    {
        return 422;
    }

    public function rejects(RouteInfo $route): bool
    {
        $exceptions = $route->getActionType()->exceptions ?? [];

        return collect($exceptions)->contains(fn (Type $exception) => $exception->isInstanceOf(Rejection::class))
            || collect(MiddlewareRejections::ofRoute($route->route))->contains(fn (string $exception) => is_a($exception, Rejection::class, true));
    }

    public function respond(Response $merged, RejectionSchemas $schemas): Response
    {
        return $merged;
    }
}
