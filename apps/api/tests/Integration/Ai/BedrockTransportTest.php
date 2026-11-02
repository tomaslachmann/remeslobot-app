<?php

use App\Domain\Ai\AiServiceProvider;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Transport\Bedrock\BedrockTransport;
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
 * Ovladač a transport Bedrock (Messages API na bedrock-runtime, streamované SSE) proti fake HTTP.
 * Volá se přes port za firmu, jako v tahu parťáka; záznam volání se commituje, proto Integration.
 * Dekódování streamu testuje AnthropicDecoderTest.
 */

uses(CistaDatabaze::class);

const BEDROCK_URL = 'https://bedrock-runtime.eu-central-1.amazonaws.com/anthropic/v1/messages';

beforeEach(function () {
    config([
        'ai.driver' => 'bedrock',
        'ai.model' => 'eu.anthropic.claude-haiku-5-5',
        'ai.bedrock.api_key' => 'test-bedrock-key',
        'ai.bedrock.region' => 'eu-central-1',
        'ai.bedrock.max_retries' => 0,
    ]);
    $this->company = Firmy::vytvor('Bára instalace');
});

function bedrockReply(?Prompt $prompt = null, ?Closure $onEvent = null): Reply
{
    return callModelFor(test()->company, $prompt ?? handOverPrompt(), $onEvent);
}

/**
 * Úspěšná odpověď Bedrocku: stream SSE.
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

it('volá Messages API na bedrock-runtime v EU s modelem z konfigurace', function () {
    Http::fake([BEDROCK_URL => streamed(sse(textTurnEvents('Dobrý den.')))]);

    bedrockReply();

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return $request->url() === BEDROCK_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-bedrock-key')
            && $request->hasHeader('anthropic-version')
            && $body['model'] === 'eu.anthropic.claude-haiku-5-5'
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
    config(['ai.model' => 'eu.anthropic.claude-sonnet-5-5']);
    Http::fake([BEDROCK_URL => streamed(sse(textTurnEvents('Dobrý den.')))]);

    bedrockReply();

    Http::assertSent(fn (Request $request) => $request->url() === BEDROCK_URL
        && $request->data()['model'] === 'eu.anthropic.claude-sonnet-5-5');
});

it('úsilí z konfigurace dá do promptu bez vlastního úsilí a zaznamená ho; úsilí promptu má přednost', function () {
    config(['ai.effort' => 'low']);
    Http::fake([BEDROCK_URL => fn () => streamed(sse(textTurnEvents('Ok.')))]);
    $own = handOverPrompt()->withEffort(Effort::High);

    bedrockReply();
    bedrockReply($own);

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

    expect(fn () => bedrockReply())->toThrow(ModelFailed::class, 'Neznámé úsilí modelu `nejvic`')
        ->and(ModelCallRecords::all()->sole()->status)->toBe('failed');
    Http::assertNothingSent();
});

it('chybu poskytovatele vrátí jako ModelFailed', function () {
    Http::fake([BEDROCK_URL => Http::response(overloaded(), 529)]);

    expect(fn () => bedrockReply())->toThrow(ModelFailed::class);
});

it('odmítnutý request zopakuje podle konfigurace a pak vrátí odpověď', function () {
    config(['ai.bedrock.max_retries' => 1]);
    Sleep::fake();
    Http::fakeSequence(BEDROCK_URL)
        ->push(overloaded(), 529)
        ->push(sse(textTurnEvents('Ok.')), 200, ['Content-Type' => 'text/event-stream']);

    expect(bedrockReply()->text())->toBe('Ok.');
    Http::assertSentCount(2);
});

it('odmítnutí, které se neopakuje, vrátí se zprávou poskytovatele', function () {
    config(['ai.bedrock.max_retries' => 2]);
    Http::fake([BEDROCK_URL => Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'messages: chybí']], 400)]);

    expect(fn () => bedrockReply())->toThrow(ModelFailed::class, 'Bedrock: HTTP 400: messages: chybí');
    Http::assertSentCount(1);
});

it('úspěšnou odpověď, která není stream, odmítne se srozumitelnou chybou a neopakuje', function (array $headers, string $contentType) {
    config(['ai.bedrock.max_retries' => 2]);
    Http::fake([BEDROCK_URL => Http::response('{"type":"message","content":[]}', 200, $headers)]);

    expect(fn () => bedrockReply())->toThrow(ModelFailed::class, "Bedrock: odpověď není stream (Content-Type `{$contentType}`, čekán `text/event-stream`).")
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => "Bedrock: odpověď není stream (Content-Type `{$contentType}`, čekán `text/event-stream`)."]]);
    Http::assertSentCount(1);
})->with([
    'JSON' => [['Content-Type' => 'application/json'], 'application/json'],
    'bez hlavičky' => [[], 'chybí'],
]);

it('stream s parametry v Content-Type přijme', function () {
    Http::fake([BEDROCK_URL => Http::response(sse(textTurnEvents('Ok.')), 200, ['Content-Type' => 'Text/Event-Stream; charset=utf-8'])]);

    expect(bedrockReply()->text())->toBe('Ok.');
});

it('bez API klíče nebo s neznámým ovladačem selže až volání a zaznamená se jako selhání', function (array $settings, string $error) {
    config($settings);
    Http::fake();

    $port = app(Model::class);

    expect(fn () => bedrockReply())->toThrow(ModelFailed::class, $error)
        ->and($port)->toBeInstanceOf(Model::class)
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => $error]]);
    Http::assertNothingSent();
})->with([
    'bez klíče' => [['ai.bedrock.api_key' => null], 'Chybí Bedrock API klíč (AWS_BEARER_TOKEN_BEDROCK).'],
    'neznámý ovladač' => [['ai.driver' => 'openai'], 'Neznámý ovladač modelu `openai` v config/ai.php.'],
]);

it('stream čte s explicitním read_timeout z konfigurace', function () {
    config(['ai.bedrock.read_timeout' => 17]);
    $options = null;
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return streamed(sse(textTurnEvents('Ok.')));
    });

    bedrockReply();

    expect($options)->toMatchArray(['read_timeout' => 17, 'timeout' => 60, 'connect_timeout' => 5]);
});

it('chybu uprostřed streamu vrátí jako ModelFailed, výjimku z $onEvent volajícího pošle dál beze změny', function () {
    $text = sse(textTurnEvents('Dobrý den.'));
    Http::fakeSequence(BEDROCK_URL)
        ->push(RecordedTransport::read(AnthropicTranslator::FORMAT, 'error-mid-stream'), 200, ['Content-Type' => 'text/event-stream'])
        ->push($text, 200, ['Content-Type' => 'text/event-stream'])
        ->push($text, 200, ['Content-Type' => 'text/event-stream']);
    $interrupted = new RuntimeException('klient zavřel spojení');
    // Samotný adaptér, bez záznamu volání: výjimku volajícího nesmí zabalit ani on.
    $adapter = new ProviderModel(
        'Bedrock',
        new AnthropicTranslator('eu.anthropic.claude-haiku-5-5', maxTokens: 100, images: new Images(Storage::fake('images'))),
        new BedrockTransport('https://bedrock-runtime.eu-central-1.amazonaws.com/anthropic', 'test-bedrock-key', timeout: 60, connectTimeout: 5, readTimeout: 30, maxRetries: 0),
    );

    expect(fn () => bedrockReply())->toThrow(ModelFailed::class, 'Overloaded')
        ->and(fn () => bedrockReply(onEvent: fn () => throw $interrupted))->toThrow(fn (RuntimeException $e) => expect($e)->toBe($interrupted))
        ->and(fn () => $adapter->reply(handOverPrompt(), fn () => throw $interrupted))->toThrow(fn (RuntimeException $e) => expect($e)->toBe($interrupted));
});

it('událost error nenese detail od poskytovatele; ten je jen v záznamu volání', function () {
    Http::fake([BEDROCK_URL => streamed(RecordedTransport::read(AnthropicTranslator::FORMAT, 'error-mid-stream'))]);
    $events = [];

    $collect = function (Event $event) use (&$events) {
        $events[] = $event->payload();
    };

    expect(fn () => bedrockReply(onEvent: $collect))->toThrow(ModelFailed::class)
        ->and(end($events))->toBe(['type' => 'error', 'category' => 'provider', 'message' => 'Model teď neodpověděl.'])
        ->and(json_encode($events))->not->toContain('Overloaded')
        ->and(recordedFailures())->toBe([['status' => 'failed', 'error' => 'Bedrock: Overloaded']]);
});

it('prázdné objekty ve schématu nástroje i ve vstupu volání pošle jako objekty: tam, zpátky i do záznamu', function () {
    $schema = '{"type":"object","properties":{"shrnuti":{"type":"string"},"filtry":{"type":"object","properties":{}}},"required":["shrnuti"]}';
    $input = '{"shrnuti":"Kape baterie","filtry":{}}';
    Http::fakeSequence(BEDROCK_URL)
        ->push(sse(stoppedEvents('tool_use', [
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'hledej', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $input]],
            ['type' => 'content_block_stop', 'index' => 0],
        ])), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Hotovo.')), 200, ['Content-Type' => 'text/event-stream']);
    $prompt = fn (Message ...$messages) => new Prompt(system: '', messages: $messages, purpose: 'test', tools: [new Tool('hledej', 'Hledá.', $schema)]);

    $reply = bedrockReply($prompt(Message::user('Ahoj')));
    bedrockReply($prompt(Message::user('Ahoj'), Message::assistant($reply), Message::toolResults(new ToolResult('toolu_01', 'nic'))));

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
