<?php

use App\Domain\Assistant\TurnFailed;
use Illuminate\Support\Facades\Http;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());
afterEach(fn () => Turns::repairInserts());

it('při opakování tahu započítá částečnou útratu selhání i cenu úspěšné odpovědi', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-key', 'ai.anthropic.max_retries' => 0]);
    $partial = [
        ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 1000, 'output_tokens' => 0]]],
        ['type' => 'error', 'error' => ['message' => 'stream přerušen']],
    ];
    Http::fakeSequence('https://api.anthropic.com/v1/messages')
        ->push(sse($partial), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Předám to.')), 200, ['Content-Type' => 'text/event-stream']);

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    expect(Turns::steps($company))->toBe(['model_failure']);
    Turns::run($company, $room);

    $calls = ModelCallRecords::all();
    $turn = Turns::all($company)[0];
    expect($calls)->toHaveCount(2)
        ->and($turn->input_tokens)->toBe($calls->sum('input_tokens'))
        ->and($turn->output_tokens)->toBe($calls->sum('output_tokens'))
        ->and($turn->cost_microusd)->toBe($calls->sum('cost_microusd'))
        ->and(Turns::steps($company))->toContain('model_failure', 'model_reply');
});
