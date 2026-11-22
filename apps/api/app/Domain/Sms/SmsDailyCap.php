<?php

namespace App\Domain\Sms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Globální denní strop SMS s kódem pro celou platformu (rozhodnutí zakladatele v #13, výše `sign_in.limits.codes_per_day`).
 * Jeden čítač sdílí kód pro přihlášení i kód k přijetí nabídky v portálu (#274); počítá jen kódy, které opravdu odejdou.
 * Při vyčerpání dostane upozornění jen provozovatel, jednou za den.
 */
final class SmsDailyCap
{
    private const string KEY = 'sms-global:codes';

    private const int DAY_SECONDS = 86400;

    /** Započítá jednu SMS s kódem; `false` = strop je vyčerpaný a SMS nesmí odejít. */
    public static function take(): bool
    {
        $max = Config::integer('sign_in.limits.codes_per_day');
        if (RateLimiter::tooManyAttempts(self::KEY, $max)) {
            if (Cache::add('sms-global-limit-alert:'.now()->toDateString(), true, self::DAY_SECONDS)) {
                Log::critical('Vyčerpaný globální denní strop SMS s kódem.', ['limit' => $max]);
            }

            return false;
        }
        RateLimiter::hit(self::KEY, self::DAY_SECONDS);

        return true;
    }

    /** Za kolik sekund strop zase pustí kód. */
    public static function retryAfter(): int
    {
        return RateLimiter::availableIn(self::KEY);
    }
}
