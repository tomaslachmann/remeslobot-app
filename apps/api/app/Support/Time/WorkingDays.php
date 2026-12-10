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

    /** Nejbližší pracovní den před `$before` (ten samotný ne), nebo `null` jako u {@see next()}. */
    public static function previous(WorkingHours $hours, LocalDate $before, HolidayCalendar $holidays, int $days = 366): ?LocalDate
    {
        $date = $before->previous();

        for ($day = 0; $day < $days; $day++, $date = $date->previous()) {
            if ($hours->on($date, $holidays) !== []) {
                return $date;
            }
        }

        return null;
    }

    /** Jestli je `$date` pracovní den. */
    public static function is(WorkingHours $hours, LocalDate $date, HolidayCalendar $holidays): bool
    {
        return $hours->on($date, $holidays) !== [];
    }

    /**
     * Den o `$count` pracovních dní dál (záporné zpět); `0` je nejbližší pracovní den od `$date` včetně,
     * `1` nejbližší po něm. `null`, když pracovní den není nablízku (prázdný týden).
     */
    public static function shift(WorkingHours $hours, LocalDate $date, int $count, HolidayCalendar $holidays): ?LocalDate
    {
        if ($count === 0) {
            return self::is($hours, $date, $holidays) ? $date : self::next($hours, $date, $holidays);
        }

        for ($step = abs($count); $step > 0 && $date !== null; $step--) {
            $date = $count > 0 ? self::next($hours, $date, $holidays) : self::previous($hours, $date, $holidays);
        }

        return $date;
    }
}
