<?php

namespace App\Http\Middleware;

use App\Domain\Company\OwnMemberships;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Otevře kontext firmy z parametru `{company}`, jen když v ní má přihlášený uživatel aktivní
 * členství (databáze to u `Actor::tradesman` neověřuje). Cizí firma i čekající pozvánka = 404.
 * Patří za {@see AuthenticateUser}.
 */
final class ActForCompany
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->route('company');
        if (! is_string($company) || OwnMemberships::roleIn($company) === null) {
            throw new NotFoundHttpException;
        }

        return CompanyContext::run(strtolower($company), function () use ($request, $next) {
            /** @var Response */
            return $next($request);
        });
    }
}
