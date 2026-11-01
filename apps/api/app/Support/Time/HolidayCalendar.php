<?php

namespace App\Support\Time;

interface HolidayCalendar
{
    /**
     * @param  string  $date  Y-m-d
     */
    public function isHoliday(string $date): bool;
}
