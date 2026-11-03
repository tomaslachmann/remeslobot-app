<?php

namespace App\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limity požadavků přihlášení (#13): žádosti o kód z SMS podle IP a globální denní strop,
 * pokusy o přihlášení a ověření podle IP. Hodnoty jsou v `config/sign_in.php`.
 */
final class RateLimits
{
    public const string SIGN_IN_CODE = 'sign-in-code';

    public const string SIGN_IN = 'sign-in';

    public static function register(): void
    {
        RateLimiter::for(self::SIGN_IN_CODE, fn (Request $request) => [
            Limit::perHour(self::limit('codes_per_ip_per_hour'))->by('ip:'.$request->ip()),
            Limit::perDay(self::limit('codes_per_day'))->by('global'),
        ]);
        RateLimiter::for(self::SIGN_IN, fn (Request $request) => Limit::perMinute(self::limit('attempts_per_ip_per_minute'))->by('ip:'.$request->ip()));
    }

    private static function limit(string $name): int
    {
        $limit = config("sign_in.limits.{$name}");

        return is_numeric($limit) ? (int) $limit : 0;
    }
}
