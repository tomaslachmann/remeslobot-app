<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations\Shift;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperation;
use App\Domain\Assistant\Tools\InputDays;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

/** Datum o počet kalendářních dní nebo týdnů dál či zpět. */
final readonly class ShiftOperation implements CalendarOperation
{
    /** Nejvíc dní, o které jde posunout (deset let). */
    public const int MAX_DAYS = 3660;

    public function name(): string
    {
        return 'shift';
    }

    public function description(): string
    {
        return 'shift: datum (date) o count dní nebo týdnů (unit) dál, záporné count zpět; třeba splatnost 21 dní od data';
    }

    public function calculate(ToolCall $call, WorkingHours $hours, HolidayCalendar $holidays): array
    {
        $from = InputDays::date($call, 'date') ?? throw new Rejection('invalid_date', InputDays::INVALID_DATE);
        $count = $call->input['count'] ?? null;
        $unit = $call->input['unit'] ?? 'days';
        if (! is_int($count) || ! in_array($unit, ['days', 'weeks'], true)) {
            throw new Rejection('invalid_shift', 'Posun chce count (celé číslo, záporné je zpět) a unit: days nebo weeks.');
        }

        $days = $unit === 'weeks' ? $count * 7 : $count;
        if (abs($days) > self::MAX_DAYS) {
            throw new Rejection('shift_out_of_range', 'Posun je moc velký, nejvýš deset let. Zkontroluj count a unit.');
        }

        try {
            return ['date' => $from, 'result' => $from->plusDays($days)];
        } catch (InvalidArgumentException) {
            throw new Rejection('shift_out_of_range', 'Výsledek je mimo kalendář. Zkontroluj datum a posun.');
        }
    }
}
