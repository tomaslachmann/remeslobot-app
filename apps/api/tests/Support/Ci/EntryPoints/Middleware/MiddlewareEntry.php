<?php

namespace Tests\Support\Ci\EntryPoints\Middleware;

use Tests\Support\Ci\EntryPoints\EntryPoint;
use Tests\Support\Ci\RouteUsage;

/**
 * Middleware: obaluje každou adresu z rout, takže ho volá každý test, který nějakou adresu volá. Změna middlewaru
 * samotného spustí celou sadu dřív; tady jde o kód, který middleware používá (odpovědi odmítnutí, idempotence).
 */
final readonly class MiddlewareEntry implements EntryPoint
{
    private const string MIDDLEWARE = 'app/Http/Middleware/';

    public function __construct(private RouteUsage $routes) {}

    public function keys(string $path, array $declared, array $strings): array
    {
        return str_starts_with($path, self::MIDDLEWARE) ? $this->routes->segments() : [];
    }

    public function called(string $literal): array
    {
        return RouteUsage::segmentsCalled($literal);
    }
}
