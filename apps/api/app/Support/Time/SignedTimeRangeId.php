<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;

/**
 * Identifikátor časového intervalu, který patří jedné firmě a jednomu členovi: čas a případné číslo
 * nese v sobě, otisk je váže na vlastníka. Podle `id` jde čas kdykoli přečíst, i když ho nikdo neuložil;
 * cizí nebo upravený `id` se nepřečte. Tvar je `prefix:od:do[:číslo]:otisk`; už vydaná `id` musí dál platit.
 */
final class SignedTimeRangeId
{
    public static function of(string $prefix, string $companyId, string $workerUserId, TimeRange $during, ?int $number = null): string
    {
        $parts = [$during->start->getTimestamp(), $during->end->getTimestamp(), ...($number === null ? [] : [$number])];

        return $prefix.':'.implode(':', $parts).':'.hash('sha256', $companyId.'|'.$workerUserId.'|'.implode('|', $parts));
    }

    /**
     * Čas a číslo z `id` téže firmy a téhož člena; `null` = `id` jim nepatří nebo není naše.
     *
     * @return array{TimeRange, int|null}|null
     */
    public static function read(string $id, string $prefix, string $companyId, string $workerUserId, bool $withNumber = false): ?array
    {
        $pattern = '/\A'.preg_quote($prefix, '/').':(\d{1,12}):(\d{1,12})'.($withNumber ? ':(\d{1,5})' : '').':[0-9a-f]{64}\z/';
        if (preg_match($pattern, $id, $parts) !== 1 || (int) $parts[1] >= (int) $parts[2]) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::createFromTimestampUTC((int) $parts[1]), CarbonImmutable::createFromTimestampUTC((int) $parts[2]));
        $number = $withNumber ? (int) $parts[3] : null;

        return hash_equals(self::of($prefix, $companyId, $workerUserId, $during, $number), $id) ? [$during, $number] : null;
    }
}
