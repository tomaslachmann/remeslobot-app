<?php

namespace App\Domain\Sms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Globální denní strop SMS s kódem pro celou platformu (rozhodnutí zakladatele v #13, výše `sign_in.limits.codes_per_day`).
 * Jeden čítač sdílí kód pro přihlášení i kód k přijetí nabídky v portálu (#274); počítá jen kódy, které opravdu odejdou.
 * Při vyčerpání dostane upozornění jen provozovatel, jednou za den ({@see self::alert()}).
 *
 * Zápočet ({@see self::take()}) smí běžet v transakci volajícího: při rollbacku se vrátí s ní, takže se počítá jen kód,
 * který opravdu odchází. Upozornění ne: jeho značku by rollback vrátil a log by se psal při každém odmítnutí.
 */
final class SmsDailyCap
{
    private const string KEY = 'sms-global:codes';

    private const int DAY_SECONDS = 86400;

    /** Započítá jednu SMS s kódem; `false` = strop je vyčerpaný, SMS nesmí odejít a volající zavolá {@see self::alert()}. */
    public static function take(): bool
    {
        if (RateLimiter::tooManyAttempts(self::KEY, self::max())) {
            return false;
        }
        RateLimiter::hit(self::KEY, self::DAY_SECONDS);

        return true;
    }

    /** Upozorní provozovatele na vyčerpaný strop, jednou za den. Volá se mimo transakci. */
    public static function alert(): void
    {
        if (Cache::add('sms-global-limit-alert:'.now()->toDateString(), true, self::DAY_SECONDS)) {
            Log::critical('Vyčerpaný globální denní strop SMS s kódem.', ['limit' => self::max()]);
        }
    }

    private static function max(): int
    {
        return Config::integer('sign_in.limits.codes_per_day');
    }

    /** Za kolik sekund strop zase pustí kód. */
    public static function retryAfter(): int
    {
        return RateLimiter::availableIn(self::KEY);
    }
}
