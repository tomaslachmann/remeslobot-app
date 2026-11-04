<?php

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Support\Time\DatabaseHolidayCalendar;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Container\ObjectGraph;

/*
 * Katalog nástrojů je singleton sestavený při startu aplikace a žije celý běh workeru (review #379
 * S7). Nástroj, který dostane v konstruktoru scoped službu (třeba svátky přes `AlternativeSlots`
 * u nástroje podržení z G1), by si ji podržel přes `forgetScopedInstances` mezi joby. Služby
 * závislé na požadavku nebo jobu nástroj resolvuje až v `run()`.
 */

it('graf katalogu nástrojů po startu aplikace nedrží žádnou scoped službu', function () {
    expect(ObjectGraph::scopedClasses(app()))->toContain(DatabaseHolidayCalendar::class)
        ->and(ObjectGraph::scopedIn(app(TurnTools::class), app()))->toBe([]);
});

it('test grafu umí selhat: nástroj se svátky v konstruktoru je v grafu katalogu', function () {
    $tools = new TurnTools([new LookupTool, new HolidayHoldingTool(app(DatabaseHolidayCalendar::class))]);

    expect(ObjectGraph::scopedIn($tools, app()))->toBe([DatabaseHolidayCalendar::class]);
});

/** Nástroj, který scoped službu dostane v konstruktoru (chyba, kterou test hlídá). */
final readonly class HolidayHoldingTool implements TurnTool
{
    public function __construct(private DatabaseHolidayCalendar $holidays) {}

    public function name(): string
    {
        return 'holiday_holding';
    }

    public function definition(): Tool
    {
        return new Tool('holiday_holding', 'Test grafu.', '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return LookupTool::class;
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
        return new ToolOutcome($this->holidays::class);
    }
}
