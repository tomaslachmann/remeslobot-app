<?php

use App\Domain\Ai\Internal\Evals\EvalCase;
use App\Domain\Ai\Internal\Evals\EvalRunner;
use App\Domain\Ai\Internal\Evals\Expectations;
use App\Domain\Ai\Internal\Recording\RecordingModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Thinking;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\CistaDatabaze;
use Tests\Support\ModelCallRecords;
use Tests\Support\RecordedTransport;

uses(CistaDatabaze::class);

it('eval Azure volá nasazení přes Responses překladač a ověřuje jej klíčem Azure', function () {
    config(['ai.driver' => 'azure', 'ai.model' => 'gpt-6-luna', 'ai.azure.endpoint' => 'https://example.openai.azure.com/', 'ai.azure.api_key' => 'test-key', 'ai.azure.deployment' => 'luna-eu']);
    Http::fake(['https://example.openai.azure.com/openai/v1/responses' => Http::response(RecordedTransport::read('openai-responses', 'text'), 200, ['Content-Type' => 'text/event-stream'])]);
    $reply = app(Model::class)->reply(new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL, thinking: Thinking::Off));
    expect($reply->text())->not->toBe('')
        ->and(ModelCallRecords::all()->sole()->provider)->toBe('azure');
    Http::assertSent(fn (Request $request) => $request->hasHeader('api-key', 'test-key') && $request->data()['model'] === 'luna-eu' && $request->data()['stream'] === true);
});

it('eval Mistral používá výhradně EU endpoint a Chat Completions překladač', function () {
    config(['ai.driver' => 'mistral', 'ai.model' => 'mistral-small-2603', 'ai.mistral.api_key' => 'test-key']);
    $stream = 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'Ahoj'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5]], JSON_THROW_ON_ERROR)."\n\ndata: [DONE]\n\n";
    Http::fake(['https://api.eu.mistral.ai/v1/chat/completions' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
    $reply = app(Model::class)->reply(new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL, thinking: Thinking::Off));
    expect($reply->text())->toBe('Ahoj')
        ->and(ModelCallRecords::all()->sole()->provider)->toBe('mistral');
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-key') && $request->data()['model'] === 'mistral-small-2603' && $request->data()['reasoning_effort'] === 'none');
});

it('u přerušeného Mistral streamu zachová poslední známé tokeny i stav neúplné spotřeby', function () {
    config(['ai.driver' => 'mistral', 'ai.model' => 'mistral-small-2603', 'ai.mistral.api_key' => 'test-key']);
    $chunk = ['choices' => [['index' => 0, 'delta' => ['content' => 'Částečná odpověď'], 'finish_reason' => null]], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5]];
    $stream = 'data: '.json_encode($chunk, JSON_THROW_ON_ERROR)."\n\ndata: {\"error\":{\"message\":\"přerušeno\"}}\n\n";
    Http::fake(['https://api.eu.mistral.ai/v1/chat/completions' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
    expect(fn () => app(Model::class)->reply(new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL, thinking: Thinking::Off)))
        ->toThrow(ModelFailed::class);
    $call = ModelCallRecords::all()->sole();
    expect([$call->status, $call->usage_state, $call->input_tokens, $call->output_tokens])->toBe(['failed', 'partial', 20, 5]);
});

it('eval sada projde přes port a sestaví report pro Mistral', function () {
    config(['ai.driver' => 'mistral', 'ai.model' => 'mistral-small-2603', 'ai.mistral.api_key' => 'test-key']);
    $chunk = ['choices' => [['index' => 0, 'delta' => ['content' => 'Ahoj'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5]];
    $stream = 'data: '.json_encode($chunk, JSON_THROW_ON_ERROR)."\n\ndata: [DONE]\n\n";
    Http::fake(['https://api.eu.mistral.ai/v1/chat/completions' => Http::response($stream, 200, ['Content-Type' => 'text/event-stream'])]);
    $case = new EvalCase('pozdrav', '', new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL, thinking: Thinking::Off), new Expectations(textContains: ['Ahoj']));
    $report = (new EvalRunner(app(RecordingModel::class)))->run([$case], 'mistral-small-2603', 'mistral');
    expect($report['summary'])->toMatchArray(['total' => 1, 'passed' => 1, 'cost_microusd' => null])
        ->and($report['cases'][0])->toMatchArray(['passed' => true, 'input_tokens' => 20, 'output_tokens' => 5, 'text' => 'Ahoj']);
});
