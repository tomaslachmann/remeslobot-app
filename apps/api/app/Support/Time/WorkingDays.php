<?php

namespace App\Support\Time;

use LogicException;

/**
 * Pracovní dny podle pracovní doby: den, kdy `WorkingHours::on()` vrací aspoň jeden úsek,
 * tedy podle nastavení má pracovní dobu a není státní svátek.
 */
final class WorkingDays
{
    /**
     * Nejbližší pracovní den po `$after` (ten samotný ne). Prázdný týden je chyba: další
     * pracovní den by nikdy nenastal.
     */
    public static function next(WorkingHours $hours, LocalDate $after, HolidayCalendar $holidays, int $days = 366): LocalDate
    {
        $date = $after->next();

        for ($day = 0; $day < $days; $day++, $date = $date->next()) {
            if ($hours->on($date, $holidays) !== []) {
                return $date;
            }
        }

        throw new LogicException("Do {$days} dní po {$after} není žádný pracovní den.");
    }
}
