<?php

namespace App\Http\Middleware;

use App\Domain\Company\MembershipRole;
use App\Domain\Company\OwnMemberships;
use App\Http\Middleware\Rejections\RejectingMiddleware;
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
final class ActForCompany implements RejectingMiddleware
{
    /** Atribut požadavku s rolí uživatele ve firmě ({@see MembershipRole}). */
    public const string ROLE = 'company_role';

    public static function rejections(): array
    {
        return [NotFoundHttpException::class];
    }

    /** Role uživatele ve firmě, kterou ověřil tento middleware; bez něj null. */
    public static function role(Request $request): ?MembershipRole
    {
        $role = $request->attributes->get(self::ROLE);

        return $role instanceof MembershipRole ? $role : null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->route('company');
        $role = is_string($company) ? OwnMemberships::roleIn($company) : null;
        if (! is_string($company) || $role === null) {
            throw new NotFoundHttpException;
        }
        // Ověřenou roli dostane kontroler, aby ji nečetl znovu.
        $request->attributes->set(self::ROLE, $role);

        return CompanyContext::run(strtolower($company), function () use ($request, $next) {
            /** @var Response */
            return $next($request);
        });
    }
}
