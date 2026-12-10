<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations\Difference;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Shift\ShiftOperation;
use App\Domain\Assistant\Tools\InputDays;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\HolidaysNotCovered;
use App\Support\Time\LocalDate;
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
        return 'difference: kolik dní je od date do to (záporné, když je to dřív) a kolik z nich je pracovních; počítá se den po date až to včetně, zpět date vyjma (jako working_days se záporným count)';
    }

    /**
     * Pracovní dny stejně jako `working_days`: dopředu den po `$from` až `$to` včetně, zpět `$to` včetně až `$from` vyjma
     * (`working_days` s count -1 z `$from` dá nejbližší pracovní den před ním), takže posun o vrácený počet z `date` dá `to`.
     */
    private function workingDays(LocalDate $from, LocalDate $to, int $days, WorkingHours $hours, HolidayCalendar $holidays): int
    {
        [$first, $last] = $days >= 0 ? [$from->next(), $to] : [$to, $from->previous()];
        $working = 0;
        for ($day = $first; $day->compare($last) <= 0; $day = $day->next()) {
            $working += WorkingDays::is($hours, $day, $holidays) ? 1 : 0;
        }

        return $days >= 0 ? $working : -$working;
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

        $result = ['date' => $from, 'to' => $to, 'days' => $days];

        try {
            return $result + ['working_days' => $this->workingDays($from, $to, $days, $hours, $holidays)];
        } catch (HolidaysNotCovered) {
            // Kalendářní rozdíl platí i v roce bez svátků, pracovní dny bez nich spočítat nejde.
            return $result + ['working_days_note' => 'Pracovní dny nespočítané: svátky pro některý rok z toho rozdílu nemám. Neodhaduj je.'];
        }
    }
}
