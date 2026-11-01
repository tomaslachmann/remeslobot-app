<?php

namespace App\Support\Time;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Svátky z tabulky `holidays`, načtené po rocích. Načtený rok platí po dobu procesu
 * (worker se po nasazení migrace se svátky musí restartovat, `queue:restart`).
 * Rok, který tabulka nepokrývá, je chyba, ne „žádný svátek“.
 */
final class DatabaseHolidayCalendar implements HolidayCalendar
{
    /** @var array<int, array<string, true>> */
    private array $years = [];

    public function isHoliday(string $date): bool
    {
        // Jiný tvar by tiše dal „není svátek“.
        if (! preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)) {
            throw new InvalidArgumentException("Neplatné datum {$date}, čekám Y-m-d.");
        }

        $year = (int) substr($date, 0, 4);

        if (! isset($this->years[$year])) {
            /** @var list<string> $dates */
            $dates = DB::table('holidays')->whereBetween('date', ["{$year}-01-01", "{$year}-12-31"])->pluck('date')->all();

            if ($dates === []) {
                throw new RuntimeException("Svátky pro rok {$year} v tabulce holidays chybí. Přidej migraci.");
            }

            $this->years[$year] = array_fill_keys($dates, true);
        }

        return isset($this->years[$year][$date]);
    }
}
