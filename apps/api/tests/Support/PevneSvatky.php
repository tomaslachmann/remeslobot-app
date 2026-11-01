<?php

namespace Tests\Support;

use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;

/**
 * Kalendář svátků pro unit testy bez databáze.
 */
final readonly class PevneSvatky implements HolidayCalendar
{
    /** @var list<string> */
    private array $dny;

    public function __construct(string ...$dny)
    {
        $this->dny = array_values($dny);
    }

    public function isHoliday(LocalDate $date): bool
    {
        return in_array((string) $date, $this->dny, true);
    }
}
