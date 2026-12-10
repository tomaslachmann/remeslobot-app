<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CalculateDate\CalculateDateTool;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperations;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Day\DayOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Difference\DifferenceOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Shift\ShiftOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\WorkingDays\WorkingDaysOperation;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\TurnTools;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\FixedHolidays;

/*
 * Kalendářní nástroj `calculate_date` (#1896, zakladatel 10. 12. 2026: „Nebylo by dobre mit i nejake kalendarni tool
 * na popis ze to vrati den atd?“): den k datu, posun, rozdíl a pracovní dny počítá kód v pásmu firmy. Operace se zkouší
 * přímo (svátky z `FixedHolidays`), nástroj v tahu nad tabulkou svátků.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** @param  array<string, mixed>  $input */
function calendarOperationCall(array $input): ToolCall
{
    return new ToolCall('call_calendar', CalculateDateTool::NAME, json_encode($input, JSON_THROW_ON_ERROR));
}

/**
 * @param  array<string, mixed>  $input
 * @return array<string, LocalDate|int> výsledky operace, svátek 25. 12. 2026 a pondělí 28. 12. jako výplata
 */
function calendarOperationResult(object $operation, array $input): array
{
    $hours = WorkingHours::default(Timezone::fromName('Europe/Prague'));

    return $operation->calculate(calendarOperationCall($input), $hours, new FixedHolidays('2026-12-24', '2026-12-25'));
}

/** Výsledek volání nástroje v tahu řemeslníka (dnes je pondělí 9. 11. 2026): [je chyba, tělo nebo text chyby]. */
function calendarToolResult(array $input): array
{
    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    $model = TradesmanTurns::ask($scene, 'Kdy to bude?', [
        Reply::withToolCall(CalculateDateTool::NAME, $input, id: 'call_calendar'),
        Reply::withText('Hotovo.'),
        ReplyTurns::checkPasses(),
    ]);
    [[$content, $isError]] = ReplyTurns::results($model);
    $text = explode("\n\nV tomto tahu", $content)[0];

    return [$isError, $isError ? $text : json_decode($text, true, 16, JSON_THROW_ON_ERROR)['body']];
}

it('den vrátí jako datum s dnem v týdnu, svátek zná podle jména a o víkendu řekne víkend', function () {
    [$isError, $body] = calendarToolResult(['operation' => 'day', 'date' => '2026-12-24']);

    expect($isError)->toBeFalse()
        ->and($body['date'])->toMatchArray(['date' => '2026-12-24', 'weekday' => 'čtvrtek', 'week' => 'týden č. 52', 'working_day' => false, 'weekend' => false, 'holiday' => 'Štědrý den'])
        ->and($body['use'])->toContain('Vypočetl to kód');

    [, $saturday] = calendarToolResult(['operation' => 'day', 'date' => '2026-11-14']);
    expect($saturday['date'])->toMatchArray(['weekday' => 'sobota', 'week' => 'tento týden', 'working_day' => false, 'weekend' => true, 'holiday' => null]);
});

it('označení týdne je stejné jako v kontextu tahu: tento, příští týden, jinak číslo týdne', function (string $date, string $week) {
    [, $body] = calendarToolResult(['operation' => 'day', 'date' => $date]);

    expect($body['date']['week'])->toBe($week);
})->with([
    'dnes (pondělí)' => ['2026-11-09', 'tento týden'],
    'neděle téhož týdne' => ['2026-11-15', 'tento týden'],
    'příští pondělí' => ['2026-11-16', 'příští týden'],
    'týden po příštím' => ['2026-11-23', 'týden po příštím'],
    'dál' => ['2026-11-30', 'týden č. 49'],
    'minulý týden' => ['2026-11-06', 'minulý týden'],
]);

it('posune o dny i týdny přes hranici měsíce a roku i do minulosti a přestupný den zná', function () {
    [, $year] = calendarToolResult(['operation' => 'shift', 'date' => '2026-12-31', 'count' => 1]);
    [, $weeks] = calendarToolResult(['operation' => 'shift', 'date' => '2026-12-31', 'count' => 5, 'unit' => 'weeks']);
    [, $back] = calendarToolResult(['operation' => 'shift', 'date' => '2026-11-09', 'count' => -10]);
    [, $leap] = calendarToolResult(['operation' => 'shift', 'date' => '2028-02-28', 'count' => 1]);

    expect($year['result'])->toMatchArray(['date' => '2027-01-01', 'weekday' => 'pátek', 'holiday' => 'Den obnovy samostatného českého státu, Nový rok'])
        ->and($weeks['result']['date'])->toBe('2027-02-04')
        ->and($back['result'])->toMatchArray(['date' => '2026-10-30', 'weekday' => 'pátek'])
        ->and($leap['result'])->toMatchArray(['date' => '2028-02-29', 'weekday' => 'úterý']);
});

it('rozdíl dvou dat dá dny a pracovní dny bez svátků, opačně záporně', function () {
    [, $forward] = calendarToolResult(['operation' => 'difference', 'date' => '2026-12-01', 'to' => '2026-12-31']);
    [, $backward] = calendarToolResult(['operation' => 'difference', 'date' => '2026-12-31', 'to' => '2026-12-01']);

    expect($forward)->toMatchArray(['days' => 30, 'working_days' => 20])
        ->and($backward)->toMatchArray(['days' => -30, 'working_days' => -20]);
});

it('pracovní dny přeskočí víkend i svátek a nejbližší pracovní den umí včetně i po', function () {
    [, $over] = calendarToolResult(['operation' => 'working_days', 'date' => '2026-12-23', 'count' => 1]);
    [, $before] = calendarToolResult(['operation' => 'working_days', 'date' => '2026-12-28', 'count' => -1]);
    [, $nearest] = calendarToolResult(['operation' => 'working_days', 'date' => '2026-11-14', 'count' => 0]);

    expect($over['result'])->toMatchArray(['date' => '2026-12-28', 'weekday' => 'pondělí', 'working_day' => true])
        ->and($before['result']['date'])->toBe('2026-12-23')
        ->and($nearest['result']['date'])->toBe('2026-11-16');
});

it('chybu pro model dá neplatné datum, rok bez svátků a posun bez čísla', function (array $input, string $hint) {
    [$isError, $text] = calendarToolResult($input);

    expect($isError)->toBeTrue()->and($text)->toContain($hint);
})->with([
    'neexistující den' => [['operation' => 'day', 'date' => '2026-02-30'], InputDays::INVALID_DATE],
    'rok bez svátků' => [['operation' => 'day', 'date' => '2040-01-10'], 'Svátky pro některý rok'],
    'posun bez čísla' => [['operation' => 'shift', 'date' => '2026-11-09'], 'count'],
]);

it('nástroj nabízí všechny druhy a v popisu říká, že kalendář firmy nečte', function () {
    $tool = app(CalculateDateTool::class)->definition();

    expect(app(CalendarOperations::class)->names())->toBe(['day', 'shift', 'difference', 'working_days'])
        ->and($tool->description)->toContain('Nečte kalendář firmy')
        ->and(json_decode($tool->parametersSchema, true)['properties']['operation']['enum'])->toBe(['day', 'shift', 'difference', 'working_days']);
});

it('posun o 29. 2., měsíc a přes Nový rok počítá přesně', function () {
    expect((string) calendarOperationResult(new ShiftOperation, ['date' => '2028-02-29', 'count' => 1])['result'])->toBe('2028-03-01')
        ->and((string) calendarOperationResult(new ShiftOperation, ['date' => '2027-02-28', 'count' => 1])['result'])->toBe('2027-03-01')
        ->and((string) calendarOperationResult(new ShiftOperation, ['date' => '2026-01-01', 'count' => -1])['result'])->toBe('2025-12-31')
        ->and((string) calendarOperationResult(new ShiftOperation, ['date' => '2028-02-29', 'count' => 52, 'unit' => 'weeks'])['result'])->toBe('2029-02-27');
});

it('rozdíl od téhož dne je nula a posun o nulu den nezmění', function () {
    expect(calendarOperationResult(new DifferenceOperation, ['date' => '2026-11-09', 'to' => '2026-11-09']))->toMatchArray(['days' => 0, 'working_days' => 0])
        ->and((string) calendarOperationResult(new ShiftOperation, ['date' => '2026-11-09', 'count' => 0])['result'])->toBe('2026-11-09');
});

it('operace odmítnou vstup, který nesedí, větou pro model', function (object $operation, array $input, string $code) {
    expect(fn () => calendarOperationResult($operation, $input))->toThrow(fn (Rejection $rejection) => $rejection->reasonCode === $code);
})->with([
    'den bez data' => [new DayOperation, ['date' => 'zítra'], 'invalid_date'],
    'rozdíl bez druhého dne' => [new DifferenceOperation, ['date' => '2026-11-09'], 'invalid_date'],
    'posun s jednotkou měsíc' => [new ShiftOperation, ['date' => '2026-11-09', 'count' => 1, 'unit' => 'months'], 'invalid_shift'],
    'posun o desítky let' => [new ShiftOperation, ['date' => '2026-11-09', 'count' => 5200, 'unit' => 'weeks'], 'shift_out_of_range'],
    'rozdíl přes desítky let' => [new DifferenceOperation, ['date' => '2026-01-01', 'to' => '2060-01-01'], 'difference_out_of_range'],
    'pracovní dny s desetinným číslem' => [new WorkingDaysOperation, ['date' => '2026-11-09', 'count' => '2'], 'invalid_count'],
]);

it('pracovní týden bez jediného dne nemá žádný pracovní den', function () {
    $empty = WorkingHours::fromArray(Timezone::fromName('Europe/Prague'), []);

    expect(WorkingDays::shift($empty, LocalDate::fromString('2026-11-09'), 1, new FixedHolidays))->toBeNull()
        ->and(WorkingDays::shift($empty, LocalDate::fromString('2026-11-09'), 0, new FixedHolidays))->toBeNull();
});
