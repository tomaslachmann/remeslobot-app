<?php

use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\Internal\OpenAiResponses\OpenAiTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Recording\RecordingModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Evals\Kinds\Reply\ReplyCase;
use App\Domain\Evals\Kinds\Reply\ReplyExpectations;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\SuiteRunner;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CleanDatabase;
use Tests\Support\ModelCallRecords;
use Tests\Support\RecordedTransport;

uses(CleanDatabase::class);

it('u selhané odpovědi OpenAI přeloží i usage z poslední chybové události', function () {
    $events = [
        ['type' => 'response.in_progress', 'response' => ['usage' => ['input_tokens' => 500, 'output_tokens' => 10]]],
        ['type' => 'response.failed', 'response' => [
            'error' => ['message' => 'přerušeno'],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200, 'input_tokens_details' => ['cached_tokens' => 300, 'cache_write_tokens' => 100]],
        ]],
    ];
    Storage::fake('images');
    $translator = new OpenAiTranslator('test-model', 1024, new Images(Storage::disk('images')));
    $inner = new ProviderModel('OpenAI', $translator, new RecordedTransport(sse($events)));
    $rates = ['input' => 1, 'output' => 2, 'cache_read' => 0.1, 'cache_write_short' => 1.25, 'cache_write_long' => 2];
    $model = new RecordingModel($inner, 'openai', 'test-model', new Pricing(['test-model' => $rates], 'test-model'), meters: app(CallMeters::class));

    expect(fn () => $model->reply(new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL)))->toThrow(ModelFailed::class, 'přerušeno');
    $call = ModelCallRecords::all()->sole();
    expect($call->usage_state)->toBe('partial')
        ->and([$call->input_tokens, $call->output_tokens, $call->cache_read_tokens, $call->cache_write_short_tokens, $call->cache_write_long_tokens])->toBe([600, 200, 300, 100, 0])
        ->and($call->cost_microusd)->toBe(1155);

    $case = new ReplyCase('partial', new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL), ReplyExpectations::fromArray(['stop_reason' => 'end_turn']), fn () => $model);
    $report = app(SuiteRunner::class)->run([$case], 1, new CallLedger);
    expect($report->summary()['cost_microusd'])->toBe(1155)
        ->and($report->cases()[0]['results'][0])->toMatchArray(['passed' => false, 'input_tokens' => 600, 'output_tokens' => 200, 'cost_microusd' => 1155]);
});
