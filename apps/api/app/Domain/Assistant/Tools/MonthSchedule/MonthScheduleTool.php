<?php

namespace App\Domain\Assistant\Tools\MonthSchedule;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\ScheduleMonth\ScheduleMonthBlock;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Čtecí nástroj `get_month_schedule(month)` (#219, „Jak vypadá listopad?“): termíny řemeslníka v celém
 * kalendářním měsíci jako blok měsíce. Kalendář je vždy uživatele, za kterého parťák jedná. Jen v rozhovoru s
 * řemeslníkem; třída rizika je čtení.
 */
final readonly class MonthScheduleTool implements Free, TurnTool
{
    public const string NAME = 'get_month_schedule';

    private const string DESCRIPTION = 'Termíny řemeslníka v celém kalendářním měsíci (listopad, příští měsíc…): '
        .'čas, zákazník, zakázka, druh a jestli je domluvený. Řemeslník je uvidí jako blok měsíce. '
        .ListCalendarEntriesTool::NOT_IN_SCHEDULE;

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"month":{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}$","description":"Měsíc YYYY-MM."}},"required":["month"]}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $month = is_string($call->input['month'] ?? null) ? $call->input['month'] : '';

        try {
            $first = LocalDate::fromString("{$month}-01");
        } catch (InvalidArgumentException) {
            return ToolOutcome::error('Takový měsíc v kalendáři není. Pošli měsíc jako YYYY-MM.');
        }
        $last = LocalDate::fromString(sprintf('%04d-%02d-%s', $first->year, $first->month, gmdate('t', $first->utcMidnight())));

        return TradesmanCalendar::schedule($run, self::NAME, ScheduleMonthBlock::NAME, $first, $last, ['month' => $month], note: ListCalendarEntriesTool::notInScheduleNote($run));
    }
}
