<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures;

use App\Domain\Evals\Cases\Shape;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Carbon;

/**
 * Čas seedu v minulosti (Minule před dovolenou, věc před třemi dny): ve formátu PHP relativně
 * k běhu (`-9 days 16:00`) v pásmu Prahy, ve kterém firmy běhů jsou. Spočítá se při načtení
 * případu, takže opakování v jednom procesu nese stejná data a totéž číslo dne.
 */
final class SeedTime
{
    private const string TIMEZONE = 'Europe/Prague';

    /** Čas z případu; `null` = „teď“ v chvíli seedu. */
    public static function parse(mixed $value, string $key): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse(Shape::string($value, $key), self::TIMEZONE);
    }

    /**
     * Pustí zápis seedu, jako by bylo `$at`: aplikace bere čas zápisu z hodin Laravelu.
     *
     * @template T
     *
     * @param-immediately-invoked-callable $write
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function during(?CarbonImmutable $at, Closure $write): mixed
    {
        if ($at === null) {
            return $write();
        }
        $before = Carbon::getTestNow();
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);

        try {
            return $write();
        } finally {
            Carbon::setTestNow($before);
            CarbonImmutable::setTestNow($before);
        }
    }

    /**
     * Texty seedu se zmínkou o dni: `{date:+1 day}` je den běhu jako `6. 11.`, `{day:+1 day}` jako
     * `2026-11-06`, `{time:+1 day 09:00}` je okamžik v ISO 8601, v obsahu do hloubky.
     */
    public static function fill(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::fill(...), $value);
        }
        if (! is_string($value)) {
            return $value;
        }
        $formats = ['date' => 'j. n.', 'day' => 'Y-m-d', 'time' => DATE_ATOM];

        return preg_replace_callback('/\{(date|day|time):([^}]+)\}/', fn (array $match): string => CarbonImmutable::parse($match[2], self::TIMEZONE)->format($formats[$match[1]]), $value);
    }
}
