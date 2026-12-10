<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations\WorkingDays;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperation;
use App\Domain\Assistant\Tools\InputDays;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;

/** Datum o počet pracovních dní dál či zpět, nebo nejbližší pracovní den. */
final readonly class WorkingDaysOperation implements CalendarOperation
{
    /** Nejvíc pracovních dní, o které jde posunout (zhruba čtyři roky). */
    public const int MAX_COUNT = 1000;

    public function name(): string
    {
        return 'working_days';
    }

    public function description(): string
    {
        return 'working_days: datum (date) o count pracovních dní dál, záporné count zpět; count 0 je nejbližší pracovní den od date včetně, 1 nejbližší po něm';
    }

    public function calculate(ToolCall $call, WorkingHours $hours, HolidayCalendar $holidays): array
    {
        $from = InputDays::date($call, 'date') ?? throw new Rejection('invalid_date', InputDays::INVALID_DATE);
        $count = $call->input['count'] ?? null;
        if (! is_int($count) || abs($count) > self::MAX_COUNT) {
            throw new Rejection('invalid_count', 'Pracovní dny chtějí count jako celé číslo, záporné je zpět, nejvýš '.self::MAX_COUNT.'.');
        }

        $result = WorkingDays::shift($hours, $from, $count, $holidays)
            ?? throw new Rejection('no_working_day', 'Pracovní den jsem nenašla, firma nemá pracovní týden.');

        return ['date' => $from, 'result' => $result];
    }
}
