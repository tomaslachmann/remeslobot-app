<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CancelsCalendarEntries;
use App\Domain\Assistant\Tools\ReadsCalendarEntries;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\ToolClasses;
use Tests\TestCase;

/*
 * Obsazení a nepřítomnosti řemeslníka (#1701, review #1704 L5 a kolo 2): nástroj, který je čte (`ReadsCalendarEntries`
 * i `CancelsCalendarEntries`, obě bere `ListCalendarEntriesTool::entriesIn()`), nesmí být na straně zákazníka. Zákazník ani telefon nesmí vědět, kdy řemeslník není nebo má obsazeno.
 */

uses(TestCase::class);

/**
 * Proč nástroj se značkou čtení nebo zrušení záznamů porušuje pravidlo; prázdné, když je v pořádku nebo značku nemá.
 *
 * @return list<string>
 */
function calendarEntriesViolations(TurnTool $tool): array
{
    if (! $tool instanceof ReadsCalendarEntries && ! $tool instanceof CancelsCalendarEntries) {
        return [];
    }
    $customer = array_filter(ToolClasses::CUSTOMER_MODES, fn (AssistantMode $mode) => in_array($mode, $tool->modes(), true));

    return $customer === [] ? [] : ["{$tool->name()}: strana zákazníka"];
}

test('nástroj, který čte nebo ruší obsazení a nepřítomnosti, není na straně zákazníka', function () {
    $violations = array_merge(...array_map(calendarEntriesViolations(...), app(TurnTools::class)->all()));

    expect($violations)->toBe([])
        ->and(array_filter(app(TurnTools::class)->all(), fn (TurnTool $tool) => $tool instanceof ReadsCalendarEntries))->not->toBe([]);
});

test('kontrola umí selhat: zákazník i telefon se ohlásí, řemeslník, Hlídač a nástroj bez značky ne', function () {
    $mock = function (string $interface, array $modes): TurnTool {
        $tool = Mockery::mock($interface);
        $tool->allows('name')->andReturn('calendar_tool');
        $tool->allows('modes')->andReturn($modes);
        assert($tool instanceof TurnTool);

        return $tool;
    };

    expect(calendarEntriesViolations($mock(ReadsCalendarEntries::class, [AssistantMode::Tradesman, AssistantMode::Watcher])))->toBe([])
        ->and(calendarEntriesViolations($mock(ReadsCalendarEntries::class, [AssistantMode::Customer])))->toBe(['calendar_tool: strana zákazníka'])
        ->and(calendarEntriesViolations($mock(ReadsCalendarEntries::class, [AssistantMode::Watcher, AssistantMode::Phone])))->toBe(['calendar_tool: strana zákazníka'])
        ->and(calendarEntriesViolations($mock(CancelsCalendarEntries::class, [AssistantMode::Tradesman])))->toBe([])
        ->and(calendarEntriesViolations($mock(CancelsCalendarEntries::class, [AssistantMode::Customer])))->toBe(['calendar_tool: strana zákazníka'])
        ->and(calendarEntriesViolations($mock(TurnTool::class, [AssistantMode::Customer])))->toBe([]);
});
