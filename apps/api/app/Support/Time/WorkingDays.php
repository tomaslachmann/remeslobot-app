<?php

namespace App\Support\Time;

/**
 * Pracovní dny podle pracovní doby: den, kdy `WorkingHours::on()` vrací aspoň jeden úsek,
 * tedy podle nastavení má pracovní dobu a není státní svátek.
 */
final class WorkingDays
{
    /**
     * Nejbližší pracovní den po `$after` (ten samotný ne), nebo `null`, když do `$days` dní
     * žádný není (prázdný týden): o tom, co pak, rozhodne volající.
     */
    public static function next(WorkingHours $hours, LocalDate $after, HolidayCalendar $holidays, int $days = 366): ?LocalDate
    {
        $date = $after->next();

        for ($day = 0; $day < $days; $day++, $date = $date->next()) {
            if ($hours->on($date, $holidays) !== []) {
                return $date;
            }
        }

        return null;
    }
}
