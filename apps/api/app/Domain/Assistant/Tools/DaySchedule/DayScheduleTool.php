<?php

namespace App\Domain\Assistant\Tools\DaySchedule;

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
use App\Domain\Assistant\Tools\TradesmanFreeTime;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\ScheduleDay\ScheduleDayBlock;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj `get_day_schedule(date)` (#219, „Co mám zítra?“): termíny řemeslníka v jednom dni
 * jako blok dne. Kalendář je uživatele, za kterého parťák jedná, v myšlení zastupovaného člena
 * ({@see TradesmanCalendar::member()}, #1171). V rozhovoru s řemeslníkem a v myšlení (Hlídač blok nikomu
 * nepředá, `WatcherMode::handOver()`); třída rizika je čtení.
 */
final readonly class DayScheduleTool implements Free, TurnTool
{
    public const string NAME = 'get_day_schedule';

    private const string DESCRIPTION = 'Termíny řemeslníka v jednom dni (zítra, ve čtvrtek…): čas, zákazník, zakázka, druh a jestli je domluvený. '
        .'Řemeslník je uvidí jako blok dne. '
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
            : TradesmanCalendar::schedule($run, self::NAME, ScheduleDayBlock::NAME, $date, $date, ['date' => (string) $date], note: ListCalendarEntriesTool::notInScheduleNote($run), blockOnly: fn (string $member, Timezone $timezone): array => ['free' => self::free($run, $member, $date, $timezone)]);
    }

    /**
     * Volná okna dne pro blok (mezery mezi termíny, #602). Den, který už skončil, firma bez pracovní doby
     * a kalendář s neznámým zdrojem je nemají: neznámé není volné a blok dne to nemá jak říct.
     *
     * @return list<array{start: string, end: string, extent: string}>
     */
    private static function free(ToolRun $run, string $member, LocalDate $date, Timezone $timezone): array
    {
        $day = $timezone->days($date, $date);
        $now = CarbonImmutable::now();
        $free = $day->end <= $now ? null : TradesmanFreeTime::windows($run, $member, $day, $now, $timezone);

        return is_array($free) && $free['unknown'] === [] ? $free['windows'] : [];
    }
}
