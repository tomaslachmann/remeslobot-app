<?php

namespace App\Http\Middleware\Rejections;

use App\Http\Routing\RouteMiddleware;
use Illuminate\Routing\Route;
use Throwable;

/**
 * Čím požadavek odmítnou middleware ({@see RejectingMiddleware}): jedno místo pro routu
 * v kontraktu (odpovědi i `security`) i pro middleware, které jiná skládá.
 */
final class MiddlewareRejections
{
    /**
     * @param  list<string>  $middleware  třídy middleware; ty, které nic nehlásí, nepřidají nic
     * @return list<class-string<Throwable>> bez opakování, v pořadí middleware
     */
    public static function of(array $middleware): array
    {
        $rejections = array_map(
            fn (string $class) => is_a($class, RejectingMiddleware::class, true) ? $class::rejections() : [],
            $middleware,
        );

        return array_values(array_unique(array_merge(...$rejections)));
    }

    /** @return list<class-string<Throwable>> */
    public static function ofRoute(Route $route): array
    {
        return self::of(array_column(RouteMiddleware::of($route), 'class'));
    }
}
