<?php

namespace App\Support\Time;

interface HolidayCalendar
{
    public function isHoliday(LocalDate $date): bool;
}
