<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations\Day;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperation;
use App\Domain\Assistant\Tools\InputDays;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\WorkingHours;

/** Den k datu: samotné datum, popis dne přidá jádro nástroje. */
final readonly class DayOperation implements CalendarOperation
{
    public function name(): string
    {
        return 'day';
    }

    public function description(): string
    {
        return 'day: co je to za den (date): den v týdnu, týden, pracovní den, víkend nebo svátek (a který)';
    }

    public function calculate(ToolCall $call, WorkingHours $hours, HolidayCalendar $holidays): array
    {
        return ['date' => InputDays::date($call, 'date') ?? throw new Rejection('invalid_date', InputDays::INVALID_DATE)];
    }
}
