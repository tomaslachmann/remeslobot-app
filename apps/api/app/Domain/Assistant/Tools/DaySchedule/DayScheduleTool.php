<?php

namespace App\Domain\Assistant\Tools\DaySchedule;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\ScheduleDay\ScheduleDayBlock;

/**
 * Čtecí nástroj `day_schedule(date)` (#219, „Co mám zítra?“): termíny řemeslníka v jednom dni
 * jako blok dne. Kalendář je vždy uživatele, za kterého parťák jedná. Jen v rozhovoru s
 * řemeslníkem; třída rizika je čtení.
 */
final readonly class DayScheduleTool implements Free, TurnTool
{
    public const string NAME = 'day_schedule';

    private const string DESCRIPTION = 'Termíny řemeslníka v jednom dni (zítra, ve čtvrtek…): čas, zákazník, zakázka, druh a jestli je domluvený. '
        .'Řemeslník je uvidí jako blok dne.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"date":'.TradesmanCalendar::DATE_SCHEMA.'},"required":["date"]}');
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
        $date = TradesmanCalendar::date($call, 'date');

        return $date === null ? ToolOutcome::error(TradesmanCalendar::INVALID_DATE)
            : TradesmanCalendar::schedule($run, self::NAME, ScheduleDayBlock::NAME, $date, $date, ['date' => (string) $date]);
    }
}
