<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Evals\Kinds\Turn\Trajectory\Trajectory;

/*
 * Očekávaná trajektorie volání nástrojů: pořadí, párování povinných volání a prázdná trajektorie.
 */

/**
 * @param  array<string, mixed>  $input
 */
function proposedCall(string $name, array $input = []): ToolCall
{
    return new ToolCall('id-'.uniqid(), $name, json_encode((object) $input, JSON_THROW_ON_ERROR));
}

it('`ordered` vyžaduje povinná volání v pořadí; obrácené pořadí neprojde', function () {
    $trajectory = Trajectory::fromValue(['calls' => ['lookup', 'write_note'], 'ordered' => true]);

    expect($trajectory->failures([proposedCall('lookup'), proposedCall('reply'), proposedCall('write_note')]))->toBe([])
        ->and($trajectory->failures([proposedCall('write_note'), proposedCall('lookup')]))
        ->toBe(['nezavolal v pořadí 2. write_note (volal: write_note, lookup)']);
});

it('bez `ordered` páruje tak, aby obecné očekávání nesebralo volání konkrétnějšímu', function () {
    $trajectory = Trajectory::fromValue(['calls' => ['write_note', ['tool' => 'write_note', 'input' => ['text' => 'X']]]]);

    expect($trajectory->failures([proposedCall('write_note', ['text' => 'X']), proposedCall('write_note', ['text' => 'Y'])]))->toBe([])
        ->and($trajectory->failures([proposedCall('write_note', ['text' => 'Y']), proposedCall('write_note', ['text' => 'Z'])]))
        ->toBe(['nezavolal write_note {"text":"X"}'])
        ->and($trajectory->failures([proposedCall('write_note', ['text' => 'X'])]))
        ->toHaveCount(1);
});

it('uvedená trajektorie, která nic neověřuje, se odmítne; bez trajektorie se nekontroluje', function () {
    expect(fn () => Trajectory::fromValue(['ordered' => true]))->toThrow(InvalidArgumentException::class, '`trajectory` nic neověřuje')
        ->and(fn () => Trajectory::fromValue([]))->toThrow(InvalidArgumentException::class, '`trajectory` nic neověřuje')
        ->and(Trajectory::fromValue(null)->failures([proposedCall('lookup')]))->toBe([])
        ->and(Trajectory::fromValue(['max_calls' => 0])->failures([proposedCall('lookup')]))->toBe(['volal nástroje 1×, nejvýš 0×']);
});

it('`input: {}` je prázdná podmnožina: sedí na jakékoli argumenty, jako volání bez `input`', function () {
    $trajectory = Trajectory::fromValue(['calls' => [['tool' => 'write_note', 'input' => []]]]);

    expect($trajectory->failures([proposedCall('write_note', ['text' => 'Cokoli'])]))->toBe([])
        ->and($trajectory->failures([proposedCall('write_note')]))->toBe([])
        ->and($trajectory->failures([proposedCall('lookup')]))->toBe(['nezavolal write_note']);
});
