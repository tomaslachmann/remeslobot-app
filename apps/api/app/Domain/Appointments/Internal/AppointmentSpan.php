<?php

namespace App\Domain\Appointments\Internal;

use App\Support\Time\TimeRange;

/**
 * Čas termínu od začátku první části do konce poslední jako okamžiky ve výsledku akce, která termín založí nebo
 * domluví. Krok v deníku za přímý zápis (`PeriodStep`) vidí jen výsledek příkazu, proto ho akce vrací (#1606, #1790).
 */
final class AppointmentSpan
{
    /**
     * @param  non-empty-list<TimeRange>  $parts
     * @return array{starts_unix: int, ends_unix: int}
     */
    public static function unix(array $parts): array
    {
        return [
            'starts_unix' => min(array_map(fn (TimeRange $part) => $part->start->getTimestamp(), $parts)),
            'ends_unix' => max(array_map(fn (TimeRange $part) => $part->end->getTimestamp(), $parts)),
        ];
    }
}
