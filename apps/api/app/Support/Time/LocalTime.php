<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeInterface;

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
}
