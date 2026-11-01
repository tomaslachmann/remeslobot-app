<?php

namespace App\Support\Time;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Svátky z tabulky `holidays`, načtené po rocích. Načtený rok platí po dobu procesu
 * (worker se po nasazení migrace se svátky musí restartovat, `queue:restart`).
 * Rok, který tabulka nepokrývá úplně, je chyba, ne „žádný svátek“: chybějící rok
 * i rok s chybějícím svátkem by jinak tiše nabízel svátek jako pracovní den.
 */
final class DatabaseHolidayCalendar implements HolidayCalendar
{
    /** Dnů pracovního klidu v roce podle zákona č. 245/2000 Sb.; žádné dva nepadnou na stejný den. */
    private const DAYS_PER_YEAR = 13;

    /** @var array<int, array<string, true>> */
    private array $years = [];

    public function isHoliday(LocalDate $date): bool
    {
        $year = $date->year;

        if (! isset($this->years[$year])) {
            /** @var list<string> $dates */
            $dates = DB::table('holidays')->whereBetween('date', ["{$year}-01-01", "{$year}-12-31"])->pluck('date')->all();

            if (count($dates) !== self::DAYS_PER_YEAR) {
                throw new RuntimeException(sprintf('Svátky pro rok %d v tabulce holidays nejsou úplné (%d z %d). Přidej migraci.', $year, count($dates), self::DAYS_PER_YEAR));
            }

            $this->years[$year] = array_fill_keys($dates, true);
        }

        return isset($this->years[$year][(string) $date]);
    }
}
