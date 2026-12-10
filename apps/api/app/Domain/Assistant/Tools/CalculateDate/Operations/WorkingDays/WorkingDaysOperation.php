<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations\WorkingDays;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperation;
use App\Domain\Assistant\Tools\InputDays;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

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

        try {
            $result = WorkingDays::shift($hours, $from, $count, $holidays);
        } catch (InvalidArgumentException) {
            throw new Rejection('working_days_out_of_range', 'Výsledek je mimo kalendář. Zkontroluj datum a count.');
        }
        // Firma bez pracovního týdne (`WorkingHours::default` ho má vždy) nemá pracovní den k nalezení.
        $result ?? throw new Rejection('no_working_day', 'Firma nemá pracovní týden, pracovní den nelze určit.');

        return ['date' => $from, 'result' => $result];
    }
}
