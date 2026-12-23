<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;

/**
 * Identifikátor časového intervalu, který patří jedné firmě a jednomu členovi: čas a případné číslo
 * nese v sobě, otisk je váže na vlastníka. Podle `id` jde čas kdykoli přečíst, i když ho nikdo neuložil;
 * cizí nebo upravený `id` se nepřečte. Tvar je `prefix:od:do[:číslo][:značka]:otisk`; už vydaná `id` musí dál platit.
 */
final class SignedTimeRangeId
{
    public static function of(string $prefix, string $companyId, string $workerUserId, TimeRange $during, ?int $number = null, ?string $label = null): string
    {
        $parts = [$during->start->getTimestamp(), $during->end->getTimestamp(), ...($number === null ? [] : [$number]), ...($label === null ? [] : [$label])];

        return $prefix.':'.implode(':', $parts).':'.hash('sha256', $companyId.'|'.$workerUserId.'|'.implode('|', $parts));
    }

    /**
     * Čas, číslo a značka z `id` téže firmy a téhož člena; `null` = `id` jim nepatří nebo není naše.
     *
     * @return array{TimeRange, int|null, string|null}|null
     */
    public static function read(string $id, string $prefix, string $companyId, string $workerUserId, bool $withNumber = false, bool $withLabel = false): ?array
    {
        $pattern = '/\A'.preg_quote($prefix, '/').':(\d{1,12}):(\d{1,12})'.($withNumber ? ':(?<number>\d{1,5})' : '').($withLabel ? ':(?<label>[a-z_]{1,32}(?:-[0-9a-f]{1,32})?)' : '').':[0-9a-f]{64}\z/';
        if (preg_match($pattern, $id, $parts) !== 1 || (int) $parts[1] >= (int) $parts[2]) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::createFromTimestampUTC((int) $parts[1]), CarbonImmutable::createFromTimestampUTC((int) $parts[2]));
        $number = $withNumber ? (int) $parts['number'] : null;
        $label = $withLabel ? $parts['label'] : null;

        return hash_equals(self::of($prefix, $companyId, $workerUserId, $during, $number, $label), $id) ? [$during, $number, $label] : null;
    }
}
