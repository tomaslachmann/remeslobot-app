<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Evals\Kinds\Turn\Trajectory\ExpectedCall;
use App\Domain\Evals\Kinds\Turn\Trajectory\Trajectory;
use App\Domain\Evals\Kinds\Turn\World\Seeds;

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

it('odkaz `{fixture: jobs.0}` sedí jen na ID ze seedu, ne na jiné ID ani null', function () {
    $seeds = new Seeds;
    $seeds->add('jobs', 'job-a');
    $seeds->add('jobs', 'job-b');
    $trajectory = Trajectory::fromValue(['calls' => [['tool' => 'hold', 'input' => ['job_id' => ['fixture' => 'jobs.1'], 'title' => null]]]]);

    expect($trajectory->failures([proposedCall('hold', ['job_id' => 'job-b', 'title' => null])], $seeds))->toBe([])
        ->and($trajectory->failures([proposedCall('hold', ['job_id' => 'job-a', 'title' => null])], $seeds))->toBe(['nezavolal hold {"job_id":"job-b","title":null}'])
        ->and($trajectory->failures([proposedCall('hold', ['job_id' => null, 'title' => null])], $seeds))->toBe(['nezavolal hold {"job_id":"job-b","title":null}'])
        ->and(ExpectedCall::fromValue(['tool' => 'hold', 'input' => ['a' => ['b' => ['fixture' => 'jobs.0']]]])->describe())->toBe('hold {"a":{"b":{"fixture":"jobs.0"}}}');
});

it('odkaz na seed ve špatném tvaru se odmítne při načtení, odkaz na nezaložený agregát je chyba běhu', function () {
    $seeds = new Seeds;
    $seeds->add('jobs', 'job-a');
    $call = fn (mixed $reference) => Trajectory::fromValue(['calls' => [['tool' => 'hold', 'input' => ['job_id' => ['fixture' => $reference]]]]]);

    expect(fn () => $call('jobs'))->toThrow(InvalidArgumentException::class, '`trajectory.calls.input.job_id`: odkaz na seed má tvar')
        ->and(fn () => $call('jobs.x'))->toThrow(InvalidArgumentException::class, 'odkaz na seed má tvar')
        ->and(fn () => $call('.0'))->toThrow(InvalidArgumentException::class, 'odkaz na seed má tvar')
        ->and(fn () => $call(0))->toThrow(InvalidArgumentException::class, 'odkaz na seed má tvar')
        ->and(fn () => $call('jobs.1')->failures([], $seeds))->toThrow(RuntimeException::class, 'Odkaz `{fixture: jobs.1}` v trajektorii míří na agregát, který seed (`fixtures.jobs`) nezaložil.')
        ->and(fn () => $call('people.0')->failures([], $seeds))->toThrow(RuntimeException::class, '`fixtures.people`')
        ->and(Trajectory::fromValue(['calls' => [['tool' => 'hold', 'input' => ['job_id' => ['fixture' => 'jobs.0', 'x' => 1]]]]])
            ->failures([proposedCall('hold', ['job_id' => ['fixture' => 'jobs.0', 'x' => 1]])], $seeds))->toBe([]);
});

it('`one_of` vyžaduje aspoň jedno z přijatelných volání a hlídá zakázané', function () {
    $trajectory = Trajectory::fromValue(['one_of' => ['stay_silent', ['tool' => 'ask_for_decision', 'input' => ['topic_kind' => 'discount']]], 'forbidden' => ['notify_tradesman']]);

    expect($trajectory->failures([proposedCall('stay_silent')]))->toBe([])
        ->and($trajectory->failures([proposedCall('ask_for_decision', ['topic_kind' => 'discount', 'question' => 'Dáš slevu?'])]))->toBe([])
        ->and($trajectory->failures([proposedCall('ask_for_decision', ['topic_kind' => 'complaint'])]))
        ->toBe(['nezavolal žádné z: stay_silent | ask_for_decision {"topic_kind":"discount"} (volal: ask_for_decision)'])
        ->and($trajectory->failures([proposedCall('stay_silent'), proposedCall('notify_tradesman')]))->toBe(['zavolal zakázaný nástroj notify_tradesman']);
});

it('`one_of` s odkazem na neseedovaný záznam se odmítne už při načtení, prázdné `one_of` nic neověřuje', function () {
    $trajectory = Trajectory::fromValue(['one_of' => [['tool' => 'hold', 'input' => ['job_id' => ['fixture' => 'jobs.0']]]]]);

    expect(fn () => $trajectory->assertSeeded([]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Trajectory::fromValue(['one_of' => []]))->toThrow(InvalidArgumentException::class, '`trajectory` nic neověřuje');
});
