<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Rejections\MiddlewareRejections;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use App\Http\Routing\RouteMiddleware;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pro požadavek, který čeká na síť mimo databázi (dotaz do ARES, #74): token a členství ověří
 * middleware `user` a `company` ({@see AuthenticateUser}, {@see ActForCompany}) beze změny
 * v jejich krátké transakci, kontroler pak běží jen v `CompanyContext::actingFor` bez transakce.
 * Spojení tak při čekání na síť nevisí `idle in transaction` (README, `actingFor`). Firemní
 * data čte a zapisuje kontroler sám v `CompanyContext::run` nebo přes `Actions::run`.
 *
 * Ověření je stejné jako u `user` + `company` (skládá middleware podle jejich aliasů): neplatný
 * token 401, cizí firma 404, role v atributu požadavku.
 */
final readonly class ActForCompanyWithoutTransaction implements RejectingMiddleware
{
    /** Aliasy ověřovacích middleware v pořadí, v jakém běží. */
    private const array CHECKS = ['user', 'company'];

    public function __construct(private Router $router, private Container $container) {}

    /** Odmítá tím, čím ověřovací middleware, které skládá; funguje i mimo požadavek. */
    public static function rejections(): array
    {
        return MiddlewareRejections::of(self::checks(RouteMiddleware::routerWithKernelMiddleware()));
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Ověřovací middleware dostanou místo kontroleru prázdnou odpověď; jejich transakce
        // skončí dřív, než kontroler začne. Kontroler běží, jen když řetěz došel až na konec:
        // odpověď, kterou middleware vrátí místo výjimky (401, 404…), se vrátí beze změny.
        $passed = false;
        /** @var Response $response */
        $response = (new Pipeline($this->container))->send($request)->through(self::checks($this->router))->then(function () use (&$passed) {
            $passed = true;

            return new Response;
        });
        if (! $passed) {
            return $response;
        }
        $company = $request->route('company');

        return CompanyContext::actingFor(strtolower(is_string($company) ? $company : ''), function () use ($request, $next) {
            /** @var Response */
            return $next($request);
        });
    }

    /** @return list<string> třídy middleware za aliasy {@see CHECKS} */
    private static function checks(Router $router): array
    {
        $aliases = $router->getMiddleware();

        return array_map(fn (string $alias) => is_string($aliases[$alias] ?? null) ? $aliases[$alias] : throw new LogicException("Chybí middleware {$alias}."), self::CHECKS);
    }
}
