<?php

namespace App\Http\Middleware;

use App\Domain\Users\AccessTokens;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use App\Models\User;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ověří Bearer token a celý požadavek pustí v `UserContext::run` jeho uživatele (#100, #13):
 * uživatelská data pak hlídá RLS. Uživatele najde jen úzká funkce podle otisku tokenu; token
 * po 90 dnech nečinnosti neprojde a každé použití ho prodlouží (#13).
 */
final readonly class AuthenticateUser implements RejectingMiddleware
{
    public function __construct(private AccessTokens $tokens) {}

    public static function rejections(): array
    {
        return [AuthenticationException::class];
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $userId = $token === null ? null : $this->tokens->userId($token);
        if ($userId === null) {
            throw new AuthenticationException;
        }

        return UserContext::run($userId, function () use ($request, $next, $userId, $token) {
            if (! $this->tokens->stillActive($userId, (string) $token)) {
                throw new AuthenticationException;
            }
            Auth::setUser(User::query()->findOrFail($userId));

            /** @var Response */
            return $next($request);
        });
    }
}
