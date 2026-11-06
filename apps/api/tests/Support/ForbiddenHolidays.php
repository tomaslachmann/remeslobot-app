<?php

namespace Tests\Support;

use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use RuntimeException;

/**
 * Kalendář svátků, na který se kód nesmí zeptat: každý dotaz je chyba testu.
 */
final readonly class ForbiddenHolidays implements HolidayCalendar
{
    public function isHoliday(LocalDate $date): bool
    {
        throw new RuntimeException("Na svátek {$date} se kód neměl ptát.");
    }
}
