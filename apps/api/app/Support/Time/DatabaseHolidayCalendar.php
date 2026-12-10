<?php

namespace App\Support\Time;

use Illuminate\Support\Facades\DB;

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

    /** @var array<int, array<string, string>|null> název svátku podle dne */
    private array $years = [];

    public function isHoliday(LocalDate $date): bool
    {
        return $this->name($date) !== null;
    }

    /**
     * Název svátku, který na den připadá, nebo `null`, když je to obyčejný den (stejná data a stejná chyba
     * nepokrytého roku jako {@see isHoliday()}).
     */
    public function name(LocalDate $date): ?string
    {
        $days = $this->year($date->year)
            ?? throw new HolidaysNotCovered(sprintf('Svátky pro rok %d v tabulce holidays nejsou úplné. Přidej migraci.', $date->year));

        return $days[(string) $date] ?? null;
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
     * @return array<string, string>|null
     */
    private function year(int $year): ?array
    {
        if (! array_key_exists($year, $this->years)) {
            /** @var array<string, string> $names */
            $names = DB::table('holidays')->whereBetween('date', ["{$year}-01-01", "{$year}-12-31"])->pluck('name', 'date')->all();

            $this->years[$year] = count($names) === self::DAYS_PER_YEAR ? $names : null;
        }

        return $this->years[$year];
    }
}
