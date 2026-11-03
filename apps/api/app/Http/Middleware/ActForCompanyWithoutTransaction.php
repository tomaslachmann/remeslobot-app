<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pro požadavek, který čeká na síť mimo databázi (dotaz do ARES, #74): token a členství ověří
 * beze změny přes {@see AuthenticateUser} a {@see ActForCompany} v jejich krátké transakci,
 * kontroler pak běží jen v `CompanyContext::actingFor` bez transakce. Spojení tak při čekání
 * na síť nevisí `idle in transaction` (README, `actingFor`). Firemní data čte a zapisuje
 * kontroler sám v `CompanyContext::run` nebo přes `Actions::run`. Výsledek ověření je stejný
 * jako u `user` + `company`: neplatný token 401, cizí firma 404, role v atributu požadavku.
 */
final readonly class ActForCompanyWithoutTransaction
{
    public function __construct(private AuthenticateUser $user, private ActForCompany $company) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Ověřovací middleware dostanou místo kontroleru prázdnou odpověď; jejich transakce
        // skončí dřív, než kontroler začne.
        $this->user->handle($request, fn (Request $request) => $this->company->handle($request, fn () => new Response));
        $company = $request->route('company');

        return CompanyContext::actingFor(strtolower(is_string($company) ? $company : ''), function () use ($request, $next) {
            /** @var Response */
            return $next($request);
        });
    }
}
