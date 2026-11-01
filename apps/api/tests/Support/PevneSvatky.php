<?php

namespace Tests\Support;

use App\Support\Time\HolidayCalendar;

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

    public function isHoliday(string $date): bool
    {
        return in_array($date, $this->dny, true);
    }
}
