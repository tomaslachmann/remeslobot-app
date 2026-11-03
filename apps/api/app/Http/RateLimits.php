<?php

namespace App\Http;

use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use App\Http\Responses\SignInError;
use App\Support\Network\ClientAddress;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limity požadavků přihlášení (#13). Adresa klienta je IPv4, nebo IPv6 síť /64
 * ({@see ClientAddress}). Globální denní strop SMS počítá jen skutečně odeslané kódy (202),
 * takže ho nevyčerpají neplatné požadavky; při jeho vyčerpání dostane upozornění jen
 * provozovatel (rozhodnutí zakladatele v #13). Odpověď 429 má tvar odmítnutí přihlášení
 * (`rate_limited`, `retry_after`).
 */
final class RateLimits
{
    public const string SIGN_IN_CODE = 'sign-in-code';

    public const string SIGN_IN = 'sign-in';

    public static function register(): void
    {
        RateLimiter::for(self::SIGN_IN_CODE, fn (Request $request) => [
            self::respond(Limit::perHour(SignInSettings::positive('limits.codes_per_ip_per_hour'))->by('ip:'.ClientAddress::key($request->ip()))),
            self::respond(Limit::perDay(SignInSettings::positive('limits.codes_per_day'))->by('sms-global')
                ->after(fn (Response $response) => $response->getStatusCode() === 202), alertOperator: true),
        ]);
        RateLimiter::for(self::SIGN_IN, fn (Request $request) => self::respond(
            Limit::perMinute(SignInSettings::positive('limits.attempts_per_ip_per_minute'))->by('ip:'.ClientAddress::key($request->ip())),
        ));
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
