<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\RepeatedCalls\Fingerprint;
use App\Domain\Assistant\RepeatedCalls\RepeatedCallGuard;
use App\Domain\Assistant\Tools\ToolOutcome;

/*
 * Hranice detekce opakování (#1275), které tah s fake modelem nepokryje: příkaz provedený mezi voláními počítadlo
 * vynuluje (čtení po zápisu může vrátit nový stav), odmítnuté volání se do počítadla nepočítá.
 */

/** Krok `tool_result` volání `lookup` se vstupem `{}`; `$resultHash` `null` = volání se neprovedlo. */
function guardStep(?string $resultHash, ?string $invocation = null, string $tool = 'lookup'): TurnStepRecord
{
    return new TurnStepRecord([
        'kind' => TurnStepKind::ToolResult,
        'tool_name' => $tool,
        'input_hash' => Fingerprint::input(new ToolCall('c', $tool, '{}')),
        'result_hash' => $resultHash,
        'action_invocation_id' => $invocation,
    ]);
}

function repeatsOf(TurnStepRecord ...$steps): ?string
{
    return (new RepeatedCallGuard)->refusal(new TurnSteps(array_values($steps)), new ToolCall('c', 'lookup', '{}'));
}

it('dvě stejná provedená volání se stejným výsledkem: třetí se odmítne', function () {
    expect(repeatsOf(guardStep('a'), guardStep('a')))->toBe(RepeatedCallGuard::REFUSAL)
        ->and(repeatsOf(guardStep('a')))->toBeNull()
        ->and(repeatsOf(guardStep('a'), guardStep('b')))->toBeNull();
});

it('odmítnuté volání do počítadla nepatří: bez otisku výsledku se nepočítá', function () {
    expect(repeatsOf(guardStep('a'), guardStep(null)))->toBeNull()
        ->and(repeatsOf(guardStep('a'), guardStep(null), guardStep('a')))->toBe(RepeatedCallGuard::REFUSAL);
});

it('příkaz jiného nástroje mezi voláními počítadlo vynuluje', function () {
    expect(repeatsOf(guardStep('a'), guardStep('a'), guardStep('x', 'invocation-1', 'write')))->toBeNull()
        ->and(repeatsOf(guardStep('a'), guardStep('x', 'invocation-1', 'write'), guardStep('a')))->toBeNull()
        ->and(repeatsOf(guardStep('x', 'invocation-1', 'write'), guardStep('a'), guardStep('a')))->toBe(RepeatedCallGuard::REFUSAL);
});

it('otisk vstupu nezávisí na pořadí klíčů a rozlišuje pořadí položek seznamu', function () {
    $call = fn (string $json) => Fingerprint::input(new ToolCall('c', 'lookup', $json));

    expect($call('{"a":1,"b":{"x":1,"y":2}}'))->toBe($call('{"b":{"y":2,"x":1},"a":1}'))
        ->and($call('{"a":[1,2]}'))->not->toBe($call('{"a":[2,1]}'))
        ->and($call('{"a":1}'))->not->toBe($call('{"a":"1"}'));
});

it('jiný nástroj se stejným vstupem a stejným výsledkem počítadlo nezvedne', function () {
    expect(repeatsOf(guardStep('a', null, 'other'), guardStep('a', null, 'other')))->toBeNull()
        ->and(repeatsOf(guardStep('a'), guardStep('a', null, 'other')))->toBeNull();
});

it('opakovaný příkaz téhož nástroje se stejným vstupem počítadlo nenuluje: shoda má přednost', function () {
    expect(repeatsOf(guardStep('a', 'invocation-1'), guardStep('a', 'invocation-2')))->toBe(RepeatedCallGuard::REFUSAL);
});

it('otisk výsledku rozliší chybu od úspěchu se stejným textem', function () {
    expect(Fingerprint::result(new ToolOutcome('Hotovo.')))->not->toBe(Fingerprint::result(ToolOutcome::error('Hotovo.')))
        ->and(Fingerprint::result(new ToolOutcome('Hotovo.')))->toBe(Fingerprint::result(new ToolOutcome('Hotovo.')));
});
