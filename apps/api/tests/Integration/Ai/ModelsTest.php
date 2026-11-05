<?php

use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Models;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;

/*
 * Port s modelem z konfigurace úkolu (`Models`): request, záznam volání i schopnosti mluví
 * o zvoleném modelu, ne o `ai.model`.
 */

uses(CistaDatabaze::class);

const MODELS_SSE = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":1,\"output_tokens\":1}}}\n\n"
    ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"index\":0,\"content_block\":{\"type\":\"text\",\"text\":\"\"}}\n\n"
    ."event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\"Ano\"}}\n\n"
    ."event: content_block_stop\ndata: {\"type\":\"content_block_stop\",\"index\":0}\n\n"
    ."event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"},\"usage\":{\"output_tokens\":1}}\n\n"
    ."event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

beforeEach(function () {
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-anthropic-key', 'ai.anthropic.max_retries' => 0]);
    Http::fake(['*' => Http::response(MODELS_SSE, 200, ['Content-Type' => 'text/event-stream'])]);
    $this->company = Firmy::vytvor('Bára instalace')->id;
    $this->prompt = new Prompt('Systém', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL);
});

it('zvolený model jde do requestu i do záznamu volání; bez volby platí `ai.model`', function (?string $id, string $expected) {
    CompanyContext::actingFor($this->company, fn () => app(Models::class)->named($id)->reply($this->prompt));

    Http::assertSent(fn (Request $request) => $request->data()['model'] === $expected);
    expect(ModelCallRecords::all()->first()->model)->toBe($expected);
})->with([
    'zvolený' => ['claude-sonnet-5-5', 'claude-sonnet-5-5'],
    'z konfigurace' => [null, 'claude-haiku-5-5'],
]);

it('výchozí model věty je rozhodnutí zakladatele: Sonnet, adaptive, low', function () {
    expect(config('ai.change_sentence'))->toMatchArray(['model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'low']);
});

it('věta o změnách volá model z `ai.change_sentence.model`, bez něj `ai.model`', function (?string $configured, string $expected) {
    config(['ai.change_sentence.model' => $configured]);

    CompanyContext::actingFor($this->company, fn () => app(ChangeSentenceModel::class)->port()->reply($this->prompt));

    Http::assertSent(fn (Request $request) => $request->data()['model'] === $expected);
})->with([
    'vlastní' => ['claude-sonnet-5-5', 'claude-sonnet-5-5'],
    'bez nastavení' => [null, 'claude-haiku-5-5'],
]);

it('schopnosti se ptají na zvolený model: Sonnet přemýšlení `off` neumí, Haiku ano', function () {
    expect(fn () => app(Models::class)->named('claude-sonnet-5-5')->assertSupports(Thinking::Off))->toThrow(ModelFailed::class, 'claude-sonnet-5-5')
        ->and(fn () => app(Models::class)->named(null)->assertSupports(Thinking::Off))->not->toThrow(ModelFailed::class);
});
