<?php

namespace App\Domain\Assistant\Tools\WeekSchedule;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\ScheduleWeek\ScheduleWeekBlock;
use App\Support\Time\LocalDate;

/**
 * Čtecí nástroj `get_week_schedule(date)` (#219, „Co mám tenhle týden?“): termíny řemeslníka v týdnu
 * (pondělí až neděle), do kterého den patří, jako blok týdne. Kalendář je uživatele, za kterého parťák jedná,
 * v myšlení zastupovaného člena ({@see TradesmanCalendar::member()}, #1171). V rozhovoru s řemeslníkem
 * a v myšlení (Hlídač blok nikomu nepředá, `WatcherMode::handOver()`); třída rizika je čtení.
 */
final readonly class WeekScheduleTool implements Free, TurnTool
{
    public const string NAME = 'get_week_schedule';

    private const string DESCRIPTION = 'Termíny řemeslníka v celém týdnu od pondělí do neděle, do kterého patří zadaný den (tenhle týden, příští týden…): '
        .'čas, zákazník, zakázka, druh a jestli je domluvený. Řemeslník je uvidí jako blok týdne. '
        .ListCalendarEntriesTool::NOT_IN_SCHEDULE;

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"date":'.InputDays::DATE_SCHEMA.'},"required":["date"]}');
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
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $date = InputDays::date($call, 'date');

        return $date === null ? ToolOutcome::error(InputDays::INVALID_DATE)
            : self::week($run, $date);
    }

    private static function week(ToolRun $run, LocalDate $date): ToolOutcome
    {
        $monday = $date;
        while ($monday->dayOfWeek() !== 1) {
            $monday = $monday->previous();
        }
        $sunday = $monday;
        for ($day = 1; $day < 7; $day++) {
            $sunday = $sunday->next();
        }

        return TradesmanCalendar::schedule($run, self::NAME, ScheduleWeekBlock::NAME, $monday, $sunday, ['from' => (string) $monday, 'to' => (string) $sunday], note: ListCalendarEntriesTool::notInScheduleNote($run));
    }
}
