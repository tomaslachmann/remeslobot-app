<?php

namespace Tests\Support;

use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;

/**
 * Kalendář svátků pro unit testy bez databáze.
 */
final readonly class FixedHolidays implements HolidayCalendar
{
    /** @var list<string> */
    private array $days;

    public function __construct(string ...$days)
    {
        $this->days = array_values($days);
    }

    public function isHoliday(LocalDate $date): bool
    {
        return in_array((string) $date, $this->days, true);
    }
}
