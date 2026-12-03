<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\FreeSlots\CalendarEvidence;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;

/*
 * Podklad kontroly z pohledu do volných časů (#714): dny před nejdřívějším začátkem z výsledku volání nejsou mezi
 * dny, do kterých se Bára podívala (`calendar_checked`), ale zvlášť jako dny, které se už nestihnou ověřit
 * (`too_late_to_verify`). Nejdřívější začátek je tu středa 11. 11. 2026 (pásmo Prahy).
 */

/**
 * Úspěšné volání `list_free_slots` za období `$from`–`$to` s výsledkem, který říká `$earliest` jako earliest_start.
 *
 * @return array{ToolCall, ToolResult}
 */
function slotsCall(string $from, string $to, string $earliest = '2026-11-11T00:00:00+01:00', string $id = 'call_slots'): array
{
    $input = json_encode(['kind' => 'survey', 'from' => $from, 'to' => $to], JSON_THROW_ON_ERROR);
    $body = json_encode(['source' => FreeSlotsTool::NAME, 'body' => ['from' => $from, 'to' => $to, 'earliest_start' => $earliest, 'windows' => []]], JSON_THROW_ON_ERROR);

    return [new ToolCall($id, FreeSlotsTool::NAME, $input), new ToolResult($id, $body)];
}

/**
 * @param  list<array{from: string, to: string}>  $days
 * @return array{kind: string, content: array<string, mixed>}
 */
function calendarFact(string $kind, array $days): array
{
    return ['kind' => $kind, 'content' => ['tool' => FreeSlotsTool::NAME, 'days' => $days]];
}

it('období celé před nejdřívějším začátkem: žádný calendar_checked, jen dny, které se nestihnou ověřit', function () {
    expect(CalendarEvidence::of([slotsCall('2026-11-09', '2026-11-10')]))->toBe([
        calendarFact(ClaimCheck::TOO_LATE_TO_VERIFY, [['from' => '2026-11-09', 'to' => '2026-11-10']]),
    ]);
});

it('období přes nejdřívější začátek: viděla jen dny od něj, dny před ním jsou zvlášť', function () {
    expect(CalendarEvidence::of([slotsCall('2026-11-09', '2026-11-13')]))->toBe([
        calendarFact(ClaimCheck::CALENDAR_CHECKED, [['from' => '2026-11-11', 'to' => '2026-11-13']]),
        calendarFact(ClaimCheck::TOO_LATE_TO_VERIFY, [['from' => '2026-11-09', 'to' => '2026-11-10']]),
    ]);
});

it('období celé za nejdřívějším začátkem: celé viděla, nic se nestihnout neověřit nemusí', function () {
    expect(CalendarEvidence::of([slotsCall('2026-11-11', '2026-11-12')]))->toBe([
        calendarFact(ClaimCheck::CALENDAR_CHECKED, [['from' => '2026-11-11', 'to' => '2026-11-12']]),
    ]);
});

it('víc volání: každé se dělí svým nejdřívějším začátkem', function () {
    expect(CalendarEvidence::of([
        slotsCall('2026-11-10', '2026-11-10', '2026-11-10T08:00:00+01:00', 'call_first'),
        slotsCall('2026-11-10', '2026-11-12', id: 'call_second'),
    ]))->toBe([
        calendarFact(ClaimCheck::CALENDAR_CHECKED, [['from' => '2026-11-10', 'to' => '2026-11-10'], ['from' => '2026-11-11', 'to' => '2026-11-12']]),
        calendarFact(ClaimCheck::TOO_LATE_TO_VERIFY, [['from' => '2026-11-10', 'to' => '2026-11-10']]),
    ]);
});

it('výsledek bez earliest_start nic nedoloží', function () {
    $call = new ToolCall('call_slots', FreeSlotsTool::NAME, '{"kind":"survey","from":"2026-11-11","to":"2026-11-11"}');

    expect(CalendarEvidence::of([[$call, new ToolResult('call_slots', 'Nečitelný výsledek')]]))->toBe([]);
});
