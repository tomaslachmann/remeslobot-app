<?php

namespace App\Support\Time;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Svátky z tabulky `holidays`, načtené po rocích. Kontejner ho drží jako `scoped`,
 * takže načtené roky platí jen po dobu jednoho požadavku nebo jobu a nová migrace
 * se svátky se projeví bez restartu workeru.
 *
 * Rok, který tabulka nepokrývá úplně, je chyba, ne „žádný svátek“: chybějící rok
 * i rok s chybějícím svátkem by jinak tiše nabízel svátek jako pracovní den.
 * Že tabulka pokrývá roky dopředu, hlídá naplánovaný `holidays:check-coverage`.
 */
final class DatabaseHolidayCalendar implements HolidayCalendar
{
    /**
     * Dnů pracovního klidu v roce podle zákona č. 245/2000 Sb.; žádné dva nepadnou
     * na stejný den. Až zákon počet změní, nahradí konstantu počet podle roku.
     */
    private const DAYS_PER_YEAR = 13;

    /** @var array<int, array<string, true>|null> */
    private array $years = [];

    public function isHoliday(LocalDate $date): bool
    {
        $days = $this->year($date->year)
            ?? throw new RuntimeException(sprintf('Svátky pro rok %d v tabulce holidays nejsou úplné. Přidej migraci.', $date->year));

        return isset($days[(string) $date]);
    }

    /**
     * Jestli tabulka pokrývá rok úplně.
     */
    public function covers(int $year): bool
    {
        return $this->year($year) !== null;
    }

    /**
     * Svátky roku, nebo null, když je tabulka nepokrývá úplně.
     *
     * @return array<string, true>|null
     */
    private function year(int $year): ?array
    {
        if (! array_key_exists($year, $this->years)) {
            /** @var list<string> $dates */
            $dates = DB::table('holidays')->whereBetween('date', ["{$year}-01-01", "{$year}-12-31"])->pluck('date')->all();

            $this->years[$year] = count($dates) === self::DAYS_PER_YEAR ? array_fill_keys($dates, true) : null;
        }

        return $this->years[$year];
    }
}
