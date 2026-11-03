<?php

namespace App\Support\Retry;

/**
 * Exponenciální odklad dalšího pokusu po opakovaném selhání: 1 s, 2 s, 4 s… nejvýš 15 min.
 * Společný pro všechno, co po selhání zkouší znovu (konzumenti logu, navazující kroky
 * návrhů); počítá se v SQL, aby počet selhání a odklad zapsal jeden příkaz.
 */
final class Backoff
{
    /** Nejdelší odklad (sekundy). */
    public const int MAX_SECONDS = 900;

    /** Exponent, od kterého je odklad vždy nejdelší (2^10 s > 900 s); dál by `power` jen přetékal. */
    private const int MAX_EXPONENT = 10;

    /** SQL expression for consecutive failures on the same item. */
    public static function failuresSql(string $previous, string $current, string $failures): string
    {
        return "case when {$previous} = {$current} then {$failures} + 1 else 1 end";
    }

    /**
     * Odklad jako výraz SQL typu `interval`.
     *
     * @param  string  $failures  výraz SQL: kolikrát po sobě to selhalo, včetně tohoto selhání (≥ 1)
     */
    public static function intervalSql(string $failures): string
    {
        return sprintf("least(power(2, least(%s - 1, %d)), %d) * interval '1 second'", $failures, self::MAX_EXPONENT, self::MAX_SECONDS);
    }
}
