<?php

use App\Domain\Ai\AiServiceProvider;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Transport\Anthropic\ApiKey;
use App\Domain\Ai\Internal\Transport\Http\StreamingHttpTransport;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
use App\Support\Tenancy\Connections;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;
use Tests\Support\RecordedTransport;

/*
 * Ovladač a transport Anthropic (Messages API, streamované SSE) proti fake HTTP.
 * Volá se přes port za firmu, jako v tahu parťáka; záznam volání se commituje, proto Integration.
 * Dekódování streamu testuje AnthropicDecoderTest.
 */

uses(CistaDatabaze::class);

const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

beforeEach(function () {
    config([
        'ai.driver' => 'anthropic',
        'ai.model' => 'claude-haiku-5-5',
        'ai.anthropic.api_key' => 'test-anthropic-key',
        'ai.anthropic.max_retries' => 0,
    ]);
    $this->company = Firmy::vytvor('Bára instalace');
});

function anthropicReply(?Prompt $prompt = null, ?Closure $onEvent = null): Reply
{
    return callModelFor(test()->company, $prompt ?? handOverPrompt(), $onEvent);
}

/**
 * Úspěšná odpověď Anthropicu: stream SSE.
 */
function streamed(string $sse): mixed
{
    return Http::response($sse, 200, ['Content-Type' => 'text/event-stream']);
}

/**
 * @return array<string, mixed>
 */
function overloaded(): array
{
    return ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']];
}

/**
 * @return list<array{status: string, error: string|null}>
 */
function recordedFailures(): array
{
    return DB::connection(Connections::RETENTION)->table('model_calls')->get(['status', 'error'])->map(fn ($row) => (array) $row)->all();
}

it('volá Anthropic Messages API s modelem z konfigurace', function () {
    Http::fake([ANTHROPIC_URL => streamed(sse(textTurnEvents('Dobrý den.')))]);

    anthropicReply();

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return $request->url() === ANTHROPIC_URL
            && $request->method() === 'POST'
            && $request->hasHeader('x-api-key', 'test-anthropic-key')
            && $request->hasHeader('anthropic-version', '2026-10-21')
            && $body['model'] === 'claude-haiku-5-5'
            && $body['stream'] === true
            && $body['max_tokens'] === 8192
            && $body['system'] === 'Jsi Bára, AI asistentka instalatéra.'
            && $body['messages'] === [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Kape mi baterie, kolik stojí výměna?']]]]
            && $body['tools'][0]['name'] === 'preda_remeslnikovi'
            && $body['tools'][0]['input_schema']['required'] === ['shrnuti']
            && $body['tools'][0]['input_schema']['additionalProperties'] === false;
    });
});

it('když se v konfiguraci změní model, volá nový model a nic jiného se nemění', function () {
    config(['ai.model' => 'claude-sonnet-5-5']);
    Http::fake([ANTHROPIC_URL => streamed(sse(textTurnEvents('Dobrý den.')))]);

    anthropicReply();

    Http::assertSent(fn (Request $request) => $request->url() === ANTHROPIC_URL
        && $request->data()['model'] === 'claude-sonnet-5-5');
});

it('úsilí z konfigurace dá do promptu bez vlastního úsilí a zaznamená ho; úsilí promptu má přednost', function () {
    config(['ai.effort' => 'low']);
    Http::fake([ANTHROPIC_URL => fn () => streamed(sse(textTurnEvents('Ok.')))]);
    $own = handOverPrompt()->withEffort(Effort::High);

    anthropicReply();
    anthropicReply($own);

    $efforts = array_map(fn (array $pair) => $pair[0]->data()['output_config']['effort'], Http::recorded()->all());
    $recorded = ModelCallRecords::all()->map(fn (stdClass $call) => json_decode($call->request, true)['effort'])->sort()->values()->all();

    expect($efforts)->toBe(['low', 'high'])
        ->and($recorded)->toBe(['high', 'low']);
});

it('neznámé úsilí v konfiguraci nahlásí jednou při startu procesu v konzoli (worker, příkaz), ale nespadne', function () {
    config(['ai.effort' => 'nejvic']);
    Exceptions::fake();

    app()->getProvider(AiServiceProvider::class)?->boot();

    Exceptions::assertReported(fn (InvalidArgumentException $e) => str_contains($e->getMessage(), 'Neznámé úsilí modelu `nejvic`'));
});

it('dotaz portu na schopnosti počítá s výchozím úsilím z konfigurace', function () {
    config(['ai.effort' => 'xhigh']);
    $model = app(Model::class);

    expect(fn () => $model->assertSupports(Thinking::Off))->toThrow(ModelFailed::class, 'neumí přemýšlení `off` s úsilím `xhigh`')
        ->and(fn () => $model->assertSupports(Thinking::Off, Effort::High))->not->toThrow(ModelFailed::class)
        ->and(fn () => $model->assertSupports(Thinking::Adaptive))->not->toThrow(ModelFailed::class);
    Http::assertNothingSent();
});

it('s neznámým úsilím v konfiguraci volání selže a zaznamená se, nic se nepošle', function () {
    config(['ai.effort' => 'nejvic']);
    Http::fake();

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, 'Neznámé úsilí modelu `nejvic`')
        ->and(ModelCallRecords::all()->sole()->status)->toBe('failed');
    Http::assertNothingSent();
});

it('chybu poskytovatele vrátí jako ModelFailed', function () {
    Http::fake([ANTHROPIC_URL => Http::response(overloaded(), 529)]);

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class);
});

it('odmítnutý request zopakuje podle konfigurace a pak vrátí odpověď', function () {
    config(['ai.anthropic.max_retries' => 1]);
    Sleep::fake();
    Http::fakeSequence(ANTHROPIC_URL)
        ->push(overloaded(), 529)
        ->push(sse(textTurnEvents('Ok.')), 200, ['Content-Type' => 'text/event-stream']);

    expect(anthropicReply()->text())->toBe('Ok.');
    Http::assertSentCount(2);
});

it('odmítnutí, které se neopakuje, vrátí se zprávou poskytovatele', function () {
    config(['ai.anthropic.max_retries' => 2]);
    Http::fake([ANTHROPIC_URL => Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'messages: chybí']], 400)]);

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, 'Anthropic: HTTP 400: messages: chybí');
    Http::assertSentCount(1);
});

it('úspěšnou odpověď, která není stream, odmítne se srozumitelnou chybou a neopakuje', function (array $headers, string $contentType) {
    config(['ai.anthropic.max_retries' => 2]);
    Http::fake([ANTHROPIC_URL => Http::response('{"type":"message","content":[]}', 200, $headers)]);

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, "Anthropic: odpověď není stream (Content-Type `{$contentType}`, čekán `text/event-stream`).")
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => "Anthropic: odpověď není stream (Content-Type `{$contentType}`, čekán `text/event-stream`)."]]);
    Http::assertSentCount(1);
})->with([
    'JSON' => [['Content-Type' => 'application/json'], 'application/json'],
    'bez hlavičky' => [[], 'chybí'],
]);

it('stream s parametry v Content-Type přijme', function () {
    Http::fake([ANTHROPIC_URL => Http::response(sse(textTurnEvents('Ok.')), 200, ['Content-Type' => 'Text/Event-Stream; charset=utf-8'])]);

    expect(anthropicReply()->text())->toBe('Ok.');
});

it('bez API klíče nebo s neznámým ovladačem selže až volání a zaznamená se jako selhání', function (array $settings, string $error) {
    config($settings);
    Http::fake();

    $port = app(Model::class);

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, $error)
        ->and($port)->toBeInstanceOf(Model::class)
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => $error]]);
    Http::assertNothingSent();
})->with([
    'bez klíče' => [['ai.anthropic.api_key' => null], 'Chybí Anthropic API klíč (ANTHROPIC_API_KEY).'],
    'neznámý ovladač' => [['ai.driver' => 'openai'], 'Neznámý ovladač modelu `openai` v config/ai.php.'],
]);

it('stream čte s explicitním read_timeout z konfigurace', function () {
    config(['ai.anthropic.read_timeout' => 17]);
    $options = null;
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return streamed(sse(textTurnEvents('Ok.')));
    });

    anthropicReply();

    expect($options)->toMatchArray(['read_timeout' => 17, 'connect_timeout' => 5])
        ->and($options['timeout'])->toBeGreaterThan(59.0)->toBeLessThanOrEqual(60.0);
});

it('chybu uprostřed streamu vrátí jako ModelFailed, výjimku z $onEvent volajícího pošle dál beze změny', function () {
    $text = sse(textTurnEvents('Dobrý den.'));
    Http::fakeSequence(ANTHROPIC_URL)
        ->push(RecordedTransport::read(AnthropicTranslator::FORMAT, 'error-mid-stream'), 200, ['Content-Type' => 'text/event-stream'])
        ->push($text, 200, ['Content-Type' => 'text/event-stream'])
        ->push($text, 200, ['Content-Type' => 'text/event-stream']);
    $interrupted = new RuntimeException('klient zavřel spojení');
    // Samotný adaptér, bez záznamu volání: výjimku volajícího nesmí zabalit ani on.
    $adapter = new ProviderModel(
        'Anthropic',
        new AnthropicTranslator('claude-haiku-5-5', maxTokens: 100, images: new Images(Storage::fake('images'))),
        new StreamingHttpTransport('https://api.anthropic.com', new ApiKey('test-anthropic-key'), timeout: 60, connectTimeout: 5, readTimeout: 30, maxRetries: 0),
    );

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, 'Overloaded')
        ->and(fn () => anthropicReply(onEvent: fn () => throw $interrupted))->toThrow(fn (RuntimeException $e) => expect($e)->toBe($interrupted))
        ->and(fn () => $adapter->reply(handOverPrompt(), fn () => throw $interrupted))->toThrow(fn (RuntimeException $e) => expect($e)->toBe($interrupted));
});

it('událost error nenese detail od poskytovatele; ten je jen v záznamu volání', function () {
    Http::fake([ANTHROPIC_URL => streamed(RecordedTransport::read(AnthropicTranslator::FORMAT, 'error-mid-stream'))]);
    $events = [];

    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };

    expect(fn () => anthropicReply(onEvent: $collect))->toThrow(ModelFailed::class)
        ->and(end($events))->toBe(['type' => 'error', 'category' => 'provider', 'message' => 'Model teď neodpověděl.'])
        ->and(json_encode($events))->not->toContain('Overloaded')
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => 'Anthropic: Overloaded']]);
});

it('prázdné objekty ve schématu nástroje i ve vstupu volání pošle jako objekty: tam, zpátky i do záznamu', function () {
    $schema = '{"type":"object","properties":{"shrnuti":{"type":"string"},"filtry":{"type":"object","properties":{}}},"required":["shrnuti"]}';
    $input = '{"shrnuti":"Kape baterie","filtry":{}}';
    Http::fakeSequence(ANTHROPIC_URL)
        ->push(sse(stoppedEvents('tool_use', [
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'hledej', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $input]],
            ['type' => 'content_block_stop', 'index' => 0],
        ])), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Hotovo.')), 200, ['Content-Type' => 'text/event-stream']);
    $prompt = fn (Message ...$messages) => new Prompt(system: '', messages: $messages, purpose: 'test', tools: [new Tool('hledej', 'Hledá.', $schema)]);

    $reply = anthropicReply($prompt(Message::user('Ahoj')));
    anthropicReply($prompt(Message::user('Ahoj'), Message::assistant($reply), Message::toolResults(new ToolResult('toolu_01', 'nic'))));

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->body())->values();
    $recorded = DB::connection(Connections::RETENTION)->table('model_calls')->orderBy('created_at')->orderBy('id')->selectRaw(<<<'SQL'
        jsonb_typeof(request #> '{tools,0,parameters_schema,properties,filtry,properties}') as schema,
        jsonb_typeof(response #> '{content,0,input,filtry}') as input
        SQL)->first();

    expect($reply->toolCalls()[0]->input)->toBe(['shrnuti' => 'Kape baterie', 'filtry' => []])
        ->and($sent[0])->toContain('"input_schema":'.$schema)
        ->and($sent[1])->toContain('"input":'.$input)
        ->and((array) $recorded)->toBe(['schema' => 'object', 'input' => 'object']);
});

it('celkový timeout během pravidelného streamu vrátí chybu portu a zapíše selhání jen jednou', function () {
    config(['ai.anthropic.timeout' => 2, 'ai.anthropic.read_timeout' => 10, 'ai.anthropic.max_retries' => 2]);
    $reads = 0;
    $events = [];
    $first = sse(array_slice(textTurnEvents('Částečná odpověď.'), 0, 3));
    $body = new PumpStream(function () use (&$reads, $first) {
        usleep(180_000);
        $reads++;

        return str_pad($reads === 1 ? $first : "event: ping\ndata: {\"type\":\"ping\"}\n\n", 8192, "\n");
    });
    Http::fake([ANTHROPIC_URL => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };
    $started = hrtime(true);
    expect(fn () => anthropicReply(onEvent: $collect))->toThrow(ModelFailed::class, 'Celkový timeout volání modelu vypršel.');
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($reads)->toBeGreaterThan(1)
        ->and($seconds)->toBeGreaterThanOrEqual(2.0)->toBeLessThan(5.0)
        ->and(end($events))->toMatchArray(['type' => 'error', 'category' => 'provider'])
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => 'Anthropic: Celkový timeout volání modelu vypršel.']])
        ->and(ModelCallRecords::all()->sole()->usage_state)->toBe('partial')
        ->and(ModelCallRecords::all()->sole()->input_tokens)->toBe(50)
        ->and(ModelCallRecords::all()->sole()->cost_microusd)->toBe(6);
    Http::assertSentCount(1);
});

it('opakování před streamem nepřekročí celkový časový rozpočet', function () {
    config(['ai.anthropic.timeout' => 1, 'ai.anthropic.max_retries' => 2]);
    Http::fake([ANTHROPIC_URL => function () {
        usleep(750_000);

        return Http::response(overloaded(), 529);
    }]);
    $started = hrtime(true);
    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, 'Celkový timeout volání modelu vypršel.');
    $seconds = (hrtime(true) - $started) / 1e9;
    expect($seconds)->toBeGreaterThanOrEqual(1.0)->toBeLessThan(4.0)
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => 'Anthropic: Celkový timeout volání modelu vypršel.']]);
    Http::assertSentCount(1);
});

it('po vyčerpání opakování vrátí původní HTTP chybu poskytovatele', function () {
    config(['ai.anthropic.max_retries' => 2]);
    Sleep::fake();
    Http::fake([ANTHROPIC_URL => Http::response(overloaded(), 529)]);

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, 'Anthropic: HTTP 529: Overloaded');
    Http::assertSentCount(3);
});

it('přerušený stream zaznamená poslední známé tokeny a cenu včetně cache', function () {
    $events = [
        ['type' => 'message_start', 'message' => ['usage' => [
            'input_tokens' => 1000, 'output_tokens' => 1, 'cache_read_input_tokens' => 500,
            'cache_creation_input_tokens' => 200,
            'cache_creation' => ['ephemeral_5m_input_tokens' => 100, 'ephemeral_1h_input_tokens' => 100],
        ]]],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => null], 'usage' => ['output_tokens' => 100]],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => null], 'usage' => ['output_tokens' => 200]],
        ['type' => 'error', 'error' => ['message' => 'stream se přerušil']],
    ];
    Http::fake([ANTHROPIC_URL => streamed(sse($events))]);

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class, 'stream se přerušil');
    $call = ModelCallRecords::all()->sole();
    expect($call->status)->toBe('failed')
        ->and($call->usage_state)->toBe('partial')
        ->and([$call->input_tokens, $call->output_tokens, $call->cache_read_tokens, $call->cache_write_5m_tokens, $call->cache_write_1h_tokens])->toBe([1000, 200, 500, 100, 100])
        ->and($call->cost_microusd)->toBe(238)
        ->and($call->response)->toBeNull();
});

it('přerušení před usage ponechá cenu neznámou, skutečná nula se pozná', function () {
    Http::fakeSequence(ANTHROPIC_URL)
        ->push(sse([['type' => 'error', 'error' => ['message' => 'bez usage']]]), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse([
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 0, 'output_tokens' => 0]]],
            ['type' => 'error', 'error' => ['message' => 'nulová usage']],
        ]), 200, ['Content-Type' => 'text/event-stream']);

    expect(fn () => anthropicReply())->toThrow(ModelFailed::class);
    expect(fn () => anthropicReply())->toThrow(ModelFailed::class);
    $calls = ModelCallRecords::all()->sortBy('created_at')->values();
    expect([$calls[0]->usage_state, $calls[0]->cost_microusd])->toBe(['unknown', null])
        ->and([$calls[1]->usage_state, $calls[1]->cost_microusd])->toBe(['partial', 0]);
});

it('uchová spotřebu i při přerušení streamu výjimkou volajícího', function () {
    Http::fake([ANTHROPIC_URL => streamed(sse(textTurnEvents('Ahoj')))]);
    $error = new RuntimeException('přerušeno volajícím');
    try {
        anthropicReply(onEvent: function () use ($error) {
            throw $error;
        });
    } catch (RuntimeException $caught) {
        expect($caught)->toBe($error);
    }
    $call = ModelCallRecords::all()->sole();
    expect($call->usage_state)->toBe('partial')
        ->and([$call->input_tokens, $call->output_tokens])->toBe([50, 1])
        ->and($call->cost_microusd)->toBe(6);
});
