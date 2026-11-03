<?php

namespace App\Http;

use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use App\Http\Responses\SignInError;
use App\Support\Network\ClientAddress;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as RouteFacade;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limity požadavků přihlášení (#13) a dotazů do registru firem (#74). Adresa klienta je IPv4,
 * nebo IPv6 síť /64 ({@see ClientAddress}). Globální denní strop SMS počítá jen skutečně odeslané kódy (202),
 * takže ho nevyčerpají neplatné požadavky; při jeho vyčerpání dostane upozornění jen
 * provozovatel (rozhodnutí zakladatele v #13). Odpověď 429 má tvar odmítnutí přihlášení
 * (`rate_limited`, `retry_after`).
 *
 * Registr firem: jeden uživatel nesmí vyčerpat limit ARES pro celý server (MF omezuje provoz
 * nad 500 dotazů za minutu z jedné adresy). Odpověď 429 má stejný tvar jako u přihlášení.
 */
final class RateLimits
{
    public const string SIGN_IN_CODE = 'sign-in-code';

    public const string SIGN_IN = 'sign-in';

    public const string BUSINESS_REGISTER = 'business-register';

    /** Dotazů do registru za minutu na uživatele; seznámení jich potřebuje jednotky. */
    private const int BUSINESS_REGISTER_PER_MINUTE = 20;

    public static function register(): void
    {
        foreach (self::limiters() as $name => $limiter) {
            RateLimiter::for($name, $limiter);
        }
    }

    /**
     * Hlídá routu limiter odsud? Jeho 429 má tvar odmítnutí (`TooManyRequests` v kontraktu).
     * Middleware v jakémkoli tvaru: `throttle:{jméno}`, `ThrottleRequests::using(…)` i ve skupině.
     */
    public static function guards(Route $route): bool
    {
        // Aliasy a skupiny middleware dá routeru až HTTP kernel; v konzoli (export kontraktu) jinak chybí.
        app(HttpKernel::class);

        return collect(RouteFacade::gatherRouteMiddleware($route))->contains(function (mixed $middleware): bool {
            if (! is_string($middleware)) {
                return false;
            }
            [$class, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');

            return is_a($class, ThrottleRequests::class, true) && array_key_exists(explode(',', $parameters)[0], self::limiters());
        });
    }

    /** @return array<string, Closure(Request): (Limit|list<Limit>)> */
    private static function limiters(): array
    {
        return [
            self::SIGN_IN_CODE => fn (Request $request) => [
                self::respond(Limit::perHour(SignInSettings::positive('limits.codes_per_ip_per_hour'))->by('ip:'.ClientAddress::key($request->ip()))),
                self::respond(Limit::perDay(SignInSettings::positive('limits.codes_per_day'))->by('sms-global')
                    ->after(fn (Response $response) => $response->getStatusCode() === 202), alertOperator: true),
            ],
            self::SIGN_IN => fn (Request $request) => self::respond(
                Limit::perMinute(SignInSettings::positive('limits.attempts_per_ip_per_minute'))->by('ip:'.ClientAddress::key($request->ip())),
            ),
            // Throttle běží před ověřením tokenu, proto klíčem je otisk tokenu, ne ID uživatele.
            self::BUSINESS_REGISTER => fn (Request $request) => self::respond(
                Limit::perMinute(self::BUSINESS_REGISTER_PER_MINUTE)->by('business-register:'.hash('sha256', (string) $request->bearerToken())),
            ),
        ];
    }

    private static function respond(Limit $limit, bool $alertOperator = false): Limit
    {
        return $limit->response(function (Request $request, array $headers) use ($alertOperator) {
            $retryAfter = $headers['Retry-After'] ?? 60;
            if ($alertOperator && Cache::add('sms-global-limit-alert:'.now()->toDateString(), true, 86400)) {
                Log::critical('Vyčerpaný globální denní strop SMS s kódem pro přihlášení.', ['limit' => SignInSettings::positive('limits.codes_per_day')]);
            }

            return SignInError::from(SignInRejected::rateLimited(is_numeric($retryAfter) ? (int) $retryAfter : 60));
        });
    }
}
