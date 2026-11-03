<?php

namespace App\Support\Time;

/**
 * Kalendář bez svátků: pro okna, která platí každý den bez ohledu na svátky (pevná zeď
 * nočního klidu odchozích zpráv).
 */
final readonly class NoHolidays implements HolidayCalendar
{
    public function isHoliday(LocalDate $date): bool
    {
        return false;
    }
}
