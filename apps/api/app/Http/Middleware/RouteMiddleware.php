<?php

namespace App\Http\Middleware;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Middleware routy jako třídy s parametry, ať je zapsaný jakkoli: alias (`throttle:…`, `user`),
 * třída (`ThrottleRequests::using(…)`) i skupina. Aliasy a skupiny zná router až od vytvoření
 * HTTP kernelu; mimo požadavek (export kontraktu) ho vytvoří sám.
 */
final class RouteMiddleware
{
    /** @return list<array{class: string, parameters: string}> */
    public static function of(Route $route): array
    {
        app(HttpKernel::class);
        $middleware = array_filter(RouteFacade::gatherRouteMiddleware($route), is_string(...));

        return array_values(array_map(function (string $item): array {
            [$class, $parameters] = array_pad(explode(':', $item, 2), 2, '');

            return ['class' => $class, 'parameters' => $parameters];
        }, $middleware));
    }
}
