<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations\Difference;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Shift\ShiftOperation;
use App\Domain\Assistant\Tools\InputDays;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;

/** Rozdíl dvou dat: počet dní a kolik z nich je pracovních. */
final readonly class DifferenceOperation implements CalendarOperation
{
    public function name(): string
    {
        return 'difference';
    }

    public function description(): string
    {
        return 'difference: kolik dní je od date do to (záporné, když je to dřív) a kolik z nich je pracovních; počítá se den po date až to včetně';
    }

    public function calculate(ToolCall $call, WorkingHours $hours, HolidayCalendar $holidays): array
    {
        $from = InputDays::date($call, 'date');
        $to = InputDays::date($call, 'to');
        if ($from === null || $to === null) {
            throw new Rejection('invalid_date', InputDays::INVALID_DATE);
        }

        $days = intdiv($to->utcMidnight() - $from->utcMidnight(), 86400);
        if (abs($days) > ShiftOperation::MAX_DAYS) {
            throw new Rejection('difference_out_of_range', 'Data jsou od sebe moc daleko, nejvýš deset let. Zkontroluj je.');
        }

        // Pracovní dny leží v (dřívější, pozdější]; opačné pořadí dává záporný počet.
        [$first, $last] = $days >= 0 ? [$from, $to] : [$to, $from];
        $working = 0;
        for ($day = $first->next(); $day->compare($last) <= 0; $day = $day->next()) {
            $working += WorkingDays::is($hours, $day, $holidays) ? 1 : 0;
        }

        return ['date' => $from, 'to' => $to, 'days' => $days, 'working_days' => $days >= 0 ? $working : -$working];
    }
}
