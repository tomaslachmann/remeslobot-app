<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Support\Registry\Named;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\HolidaysNotCovered;
use App\Support\Time\LocalDate;
use App\Support\Time\WorkingHours;

/**
 * Druh počítání s daty nástroje `calculate_date`: jméno je hodnota argumentu `operation`. Počítá kód,
 * model nikdy; dny ve výsledku popíše jádro nástroje (den v týdnu, týden, pracovní den, svátek).
 */
interface CalendarOperation extends Named
{
    /** Věta pro model do popisu nástroje: co operace dělá a jaká pole chce. */
    public function description(): string;

    /**
     * @param  WorkingHours  $hours  pracovní týden, podle kterého se počítají pracovní dny
     * @return array<string, LocalDate|int|string> pojmenované výsledky: dny jádro popíše, čísla a věty pro model zůstanou
     *
     * @throws HolidaysNotCovered rok bez svátků, když operace potřebuje pracovní dny a bez nich se neobejde
     * @throws Rejection vstup nesedí k operaci nebo je mimo rozsah; věta je pro model
     */
    public function calculate(ToolCall $call, WorkingHours $hours, HolidayCalendar $holidays): array;
}
