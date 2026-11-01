<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Převod okamžiku na „den“ firmy (ADR 0038). Den se ukládá při zápisu, protože
 * `AT TIME ZONE` nejde do generovaného sloupce a den se nesmí posunout se změnou času.
 */
final class LocalTime
{
    public static function localDate(DateTimeInterface $instant, string $timezone): string
    {
        return CarbonImmutable::instance($instant)->setTimezone(Timezone::iana($timezone))->toDateString();
    }

    /**
     * Ověří kalendářní datum ve tvaru Y-m-d, které opravdu existuje (ne 2026-02-30).
     */
    public static function assertDate(string $date): void
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');

        if (! $day instanceof CarbonImmutable || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("Neplatné datum {$date}, čekám Y-m-d.");
        }
    }
}
