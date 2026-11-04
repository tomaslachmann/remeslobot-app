<?php

namespace App\Http\Routing;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Introspekce middleware routy (pro kontrakt a limiter 429), samo middleware není: middleware
 * jako třídy s parametry, ať je zapsané jakkoli, alias (`throttle:…`, `user`), třída
 * (`ThrottleRequests::using(…)`) i skupina.
 */
final class RouteMiddleware
{
    /**
     * Vedlejší efekt: vytvoří HTTP kernel, pokud ještě není ({@see routerWithKernelMiddleware}).
     *
     * @return list<array{class: string, parameters: string}>
     */
    public static function of(Route $route): array
    {
        $middleware = array_filter(self::routerWithKernelMiddleware()->gatherRouteMiddleware($route), is_string(...));

        return array_values(array_map(function (string $item): array {
            [$class, $parameters] = array_pad(explode(':', $item, 2), 2, '');

            return ['class' => $class, 'parameters' => $parameters];
        }, $middleware));
    }

    /**
     * Router s aliasy a skupinami middleware. Ty routeru předá až vytvořený HTTP kernel; za
     * požadavku už existuje, mimo něj (export kontraktu, konzole, test) ho tato metoda vytvoří.
     */
    public static function routerWithKernelMiddleware(): Router
    {
        app(HttpKernel::class);

        return app(Router::class);
    }
}
