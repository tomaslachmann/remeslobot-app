<?php

namespace App\Support\Time;

use Illuminate\Support\Facades\DB;

/**
 * Svátky z tabulky `holidays`, načtené po rocích.
 */
final class DatabaseHolidayCalendar implements HolidayCalendar
{
    /** @var array<int, array<string, true>> */
    private array $years = [];

    public function isHoliday(string $date): bool
    {
        $year = (int) substr($date, 0, 4);

        $this->years[$year] ??= array_fill_keys(
            DB::table('holidays')
                ->whereBetween('date', ["{$year}-01-01", "{$year}-12-31"])
                ->pluck('date')
                ->map(fn (mixed $d) => is_string($d) ? $d : '')
                ->all(),
            true,
        );

        return isset($this->years[$year][$date]);
    }
}
