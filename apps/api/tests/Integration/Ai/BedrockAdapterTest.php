<?php

use Anthropic\Client;
use App\Domain\Ai\Internal\BedrockModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
use App\Support\Tenancy\Connections;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

/*
 * Skutečný adaptér proti fake HTTP: Bedrock Messages API na bedrock-runtime, streamované SSE.
 * Volá se přes port za firmu, jako v tahu parťáka; záznam volání se commituje, proto Integration.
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
    $this->firma = Firmy::vytvor('Bára instalace');
});

/**
 * Odpověď modelu: přemýšlení, text po kouscích a volání nástroje.
 *
 * @return list<array<string, mixed>>
 */
function toolTurnEvents(string $model = 'claude-haiku-5-5'): array
{
    return [
        ['type' => 'message_start', 'message' => [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $model, 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 1, 'cache_read_input_tokens' => 800, 'cache_creation_input_tokens' => 0],
        ]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig-abc']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Dobrý den, jsem AI. ']],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Předám to.']],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'preda_remeslnikovi', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"shrnuti": "Kape ']],
        ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => 'baterie"}']],
        ['type' => 'content_block_stop', 'index' => 2],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 85]],
        ['type' => 'message_stop'],
    ];
}

function odpovedBedrocku(?Prompt $prompt = null, ?Closure $onText = null): Reply
{
    return zavolejModelZa(test()->firma, $prompt ?? bedrockPrompt(), $onText);
}

function streamResponse(array $events): array
{
    return [BEDROCK_URL => Http::response(sse($events), 200, ['Content-Type' => 'text/event-stream'])];
}

function bedrockPrompt(array $messages = []): Prompt
{
    return new Prompt(
        system: 'Jsi Bára, AI asistentka instalatéra.',
        messages: $messages ?: [Message::user('Kape mi baterie, kolik stojí výměna?')],
        purpose: 'test',
        tools: [new Tool('preda_remeslnikovi', 'Předá dotaz řemeslníkovi.', <<<'JSON'
            {"type": "object", "properties": {"shrnuti": {"type": "string"}}, "required": ["shrnuti"], "additionalProperties": false}
            JSON)],
    );
}

it('streamuje text a vrátí volání nástroje, přemýšlení i spotřebu', function () {
    Http::fake(streamResponse(toolTurnEvents()));
    $chunks = [];

    $reply = odpovedBedrocku(bedrockPrompt(), function (string $chunk) use (&$chunks) {
        $chunks[] = $chunk;
    });

    expect($chunks)->toBe(['Dobrý den, jsem AI. ', 'Předám to.'])
        ->and($reply->text())->toBe('Dobrý den, jsem AI. Předám to.')
        ->and($reply->stopReason)->toBe(StopReason::ToolUse)
        ->and($reply->toolCalls())->toHaveCount(1)
        ->and($reply->toolCalls()[0]->id)->toBe('toolu_01')
        ->and($reply->toolCalls()[0]->input)->toBe(['shrnuti' => 'Kape baterie'])
        ->and($reply->content[0])->toBeInstanceOf(OpaqueBlock::class)
        ->and($reply->content[0]->toArray())->toEqual(['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-abc'])
        ->and($reply->usage->inputTokens)->toBe(1200)
        ->and($reply->usage->outputTokens)->toBe(85)
        ->and($reply->usage->cacheReadTokens)->toBe(800);
});

it('volá Messages API na bedrock-runtime v EU s modelem z konfigurace', function () {
    Http::fake(streamResponse(textTurnEvents('Dobrý den.')));

    odpovedBedrocku();

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return $request->url() === BEDROCK_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-bedrock-key')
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

it('pošle odpověď s přemýšlením a výsledek nástroje zpátky beze změny', function () {
    Http::fakeSequence(BEDROCK_URL)
        ->push(sse(toolTurnEvents()), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Předáno, ozve se vám.')), 200, ['Content-Type' => 'text/event-stream']);

    $first = bedrockPrompt();
    $reply = odpovedBedrocku($first);
    $final = odpovedBedrocku(bedrockPrompt([
        ...$first->messages,
        Message::assistant($reply),
        Message::toolResults(new ToolResult('toolu_01', 'předáno')),
    ]));

    expect($final->text())->toBe('Předáno, ozve se vám.');

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
    expect($sent[1]['messages'][1])->toEqual(['role' => 'assistant', 'content' => [
        ['signature' => 'sig-abc', 'thinking' => '', 'type' => 'thinking'],
        ['text' => 'Dobrý den, jsem AI. Předám to.', 'type' => 'text'],
        ['id' => 'toolu_01', 'input' => ['shrnuti' => 'Kape baterie'], 'name' => 'preda_remeslnikovi', 'type' => 'tool_use'],
    ]])->and($sent[1]['messages'][2])->toEqual(['role' => 'user', 'content' => [
        ['tool_use_id' => 'toolu_01', 'content' => 'předáno', 'is_error' => false, 'type' => 'tool_result'],
    ]]);
});

it('když se v konfiguraci změní model, volá nový model a nic jiného se nemění', function () {
    config(['ai.model' => 'eu.anthropic.claude-sonnet-5-5']);
    Http::fake(streamResponse(textTurnEvents('Dobrý den.')));

    odpovedBedrocku();

    Http::assertSent(fn (Request $request) => $request->url() === BEDROCK_URL
        && $request->data()['model'] === 'eu.anthropic.claude-sonnet-5-5');
});

it('předá úsilí z konfigurace', function () {
    config(['ai.effort' => 'low']);
    Http::fake(streamResponse(textTurnEvents('Ok.')));

    odpovedBedrocku();

    Http::assertSent(fn (Request $request) => $request->data()['output_config'] === ['effort' => 'low']);
});

it('chybu poskytovatele vrátí jako ModelFailed', function () {
    Http::fake([BEDROCK_URL => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

    expect(fn () => odpovedBedrocku())->toThrow(ModelFailed::class);
});

it('HTTP klient k Bedrocku je jeden na proces, model se čte z konfigurace při každém získání portu', function () {
    Http::fake(streamResponse(textTurnEvents('Ok.')));
    $klient = app(Client::class);
    config(['ai.model' => 'eu.anthropic.claude-sonnet-5-5']);

    odpovedBedrocku();

    expect(app(Client::class))->toBe($klient);
    Http::assertSent(fn (Request $request) => $request->data()['model'] === 'eu.anthropic.claude-sonnet-5-5');
});

it('bez API klíče nebo s neznámým ovladačem selže až volání a zaznamená se jako selhání', function (array $nastaveni, string $chyba) {
    config($nastaveni);
    Http::fake();

    $port = app(Model::class);

    expect(fn () => odpovedBedrocku())->toThrow(ModelFailed::class, $chyba)
        ->and($port)->toBeInstanceOf(Model::class)
        ->and(DB::connection(Connections::RETENTION)->table('model_calls')->get(['status', 'error'])->map(fn ($zaznam) => (array) $zaznam)->all())
        ->toBe([['status' => 'failed', 'error' => $chyba]]);
    Http::assertNothingSent();
})->with([
    'bez klíče' => [['ai.bedrock.api_key' => null], 'Chybí Bedrock API klíč (AWS_BEARER_TOKEN_BEDROCK).'],
    'neznámý ovladač' => [['ai.driver' => 'openai'], 'Neznámý ovladač modelu `openai` v config/ai.php.'],
]);

it('stream čte s explicitním read_timeout z konfigurace', function () {
    config(['ai.bedrock.read_timeout' => 17]);
    $volby = null;
    Http::fake(function (Request $request, array $options) use (&$volby) {
        $volby = $options;

        return Http::response(sse(textTurnEvents('Ok.')), 200, ['Content-Type' => 'text/event-stream']);
    });

    odpovedBedrocku();

    expect($volby)->toMatchArray(['read_timeout' => 17, 'timeout' => 60, 'connect_timeout' => 5]);
});

it('chybu uprostřed streamu vrátí jako ModelFailed, výjimku z $onText volajícího pošle dál beze změny', function () {
    $udalosti = textTurnEvents('Dobrý den.');
    Http::fakeSequence(BEDROCK_URL)
        ->push(sse([...array_slice($udalosti, 0, 3), ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]]), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse($udalosti), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse($udalosti), 200, ['Content-Type' => 'text/event-stream']);
    $prerusil = new RuntimeException('klient zavřel spojení');
    // Samotný adaptér, bez záznamu volání: výjimku volajícího nesmí zabalit ani on.
    $adapter = new BedrockModel(app(Client::class), model: 'eu.anthropic.claude-haiku-5-5', maxTokens: 100, effort: null);

    expect(fn () => odpovedBedrocku())->toThrow(ModelFailed::class, 'Overloaded')
        ->and(fn () => odpovedBedrocku(onText: fn () => throw $prerusil))->toThrow(fn (RuntimeException $e) => expect($e)->toBe($prerusil))
        ->and(fn () => $adapter->reply(bedrockPrompt(), fn () => throw $prerusil))->toThrow(fn (RuntimeException $e) => expect($e)->toBe($prerusil));
});

/**
 * @return list<array<string, mixed>>
 */
function zastaveniEvents(string $stopReason, array $bloky): array
{
    return [
        ['type' => 'message_start', 'message' => [
            'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 1],
        ]],
        ...$bloky,
        ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 5]],
        ['type' => 'message_stop'],
    ];
}

it('došlé kontextové okno vrátí odpověď s důvodem, ne selhání', function () {
    Http::fake(streamResponse(zastaveniEvents('model_context_window_exceeded', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Část odpovědi']],
        ['type' => 'content_block_stop', 'index' => 0],
    ])));

    $reply = odpovedBedrocku();

    expect($reply->stopReason)->toBe(StopReason::ModelContextWindowExceeded)
        ->and($reply->text())->toBe('Část odpovědi');
});

it('neznámý důvod zastavení vrátí odpověď s důvodem Unknown', function () {
    Http::fake(streamResponse(zastaveniEvents('neco_noveho', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hotovo']],
        ['type' => 'content_block_stop', 'index' => 0],
    ])));

    expect(odpovedBedrocku()->stopReason)->toBe(StopReason::Unknown);
});

it('useknuté volání nástroje na max_tokens nevrátí, odpověď skončí s MaxTokens', function () {
    Http::fake(streamResponse(zastaveniEvents('max_tokens', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Předám to.']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_02', 'name' => 'preda_remeslnikovi', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"shrnuti": "Kap']],
    ])));

    $reply = odpovedBedrocku();

    expect($reply->stopReason)->toBe(StopReason::MaxTokens)
        ->and($reply->toolCalls())->toBe([])
        ->and($reply->text())->toBe('Předám to.');
});

it('prázdný textový blok v odpovědi nenechá', function () {
    Http::fake(streamResponse(zastaveniEvents('tool_use', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_03', 'name' => 'preda_remeslnikovi', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"shrnuti": "x"}']],
        ['type' => 'content_block_stop', 'index' => 1],
    ])));

    $reply = odpovedBedrocku();

    expect($reply->content)->toHaveCount(1)
        ->and($reply->toolCalls()[0]->id)->toBe('toolu_03');
});

it('nedokončené volání nástroje nevrátí ani u jiného useknutí než max_tokens', function (string $duvod) {
    Http::fake(streamResponse(zastaveniEvents($duvod, [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_04', 'name' => 'preda_remeslnikovi', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"shrnuti": "Kap']],
    ])));

    expect(odpovedBedrocku()->toolCalls())->toBe([]);
})->with(['model_context_window_exceeded', 'refusal', 'neco_noveho']);

it('volání nástroje bez vstupu u useknutí nevrátí', function () {
    Http::fake(streamResponse(zastaveniEvents('max_tokens', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_05', 'name' => 'preda_remeslnikovi', 'input' => (object) []]],
    ])));

    expect(odpovedBedrocku()->toolCalls())->toBe([]);
});

it('useknuté přemýšlení bez podpisu nevrátí', function () {
    Http::fake(streamResponse(zastaveniEvents('max_tokens', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Zvažuji…']],
    ])));

    expect(odpovedBedrocku()->content)->toBe([]);
});

it('blok neznámého typu nezahodí odpověď: vrátí ho beze změny a v dalším kole ho tak pošle zpátky', function () {
    $neznamy = ['type' => 'novy_blok', 'id' => 'nb_1', 'obsah' => ['klic' => 'hodnota']];
    Http::fakeSequence(BEDROCK_URL)
        ->push(sse(zastaveniEvents('end_turn', [
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $neznamy],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Hotovo']],
            ['type' => 'content_block_stop', 'index' => 1],
        ])), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Dál.')), 200, ['Content-Type' => 'text/event-stream']);

    $reply = odpovedBedrocku();
    odpovedBedrocku(bedrockPrompt([Message::user('Ahoj'), Message::assistant($reply), Message::user('A dál?')]));

    expect($reply->text())->toBe('Hotovo')
        ->and($reply->content[0])->toBeInstanceOf(OpaqueBlock::class)
        ->and(json_decode($reply->content[0]->json, true))->toEqual($neznamy)
        ->and(Http::recorded()[1][0]->data()['messages'][1]['content'][0])->toEqual($neznamy);
});

it('neznámý blok s deltami drží surový: vstup z delt i prázdné objekty pošle v dalším kole beze změny', function () {
    // Pořadí klíčů určuje SDK, na obsahu bloku nezáleží.
    $sVstupem = '{"type":"server_tool_use","id":"srv_1","input":{"dotaz":"baterie","filtry":{},"seznam":[]},"name":"hledani"}';
    $prazdny = '{"type":"server_tool_use","id":"srv_2","input":{},"name":"hledani"}';
    $sTextem = '{"type":"novy_blok","text":"skryte"}';
    Http::fakeSequence(BEDROCK_URL)
        ->push(sse(zastaveniEvents('end_turn', [
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'hledani', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"dotaz": "baterie", ']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '"filtry": {}, "seznam": []}']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srv_2', 'name' => 'hledani', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '']],
            ['type' => 'content_block_stop', 'index' => 1],
            // Textová delta do jiného než textového bloku patří bloku, volajícímu se nestreamuje.
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'novy_blok', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'text_delta', 'text' => 'skryte']],
            ['type' => 'content_block_stop', 'index' => 2],
            ['type' => 'content_block_start', 'index' => 3, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'text_delta', 'text' => 'Hotovo']],
            ['type' => 'content_block_stop', 'index' => 3],
        ])), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Dál.')), 200, ['Content-Type' => 'text/event-stream']);
    $text = [];

    $reply = odpovedBedrocku(onText: function (string $kus) use (&$text) {
        $text[] = $kus;
    });
    odpovedBedrocku(bedrockPrompt([Message::user('Ahoj'), Message::assistant($reply), Message::user('A dál?')]));

    expect($text)->toBe(['Hotovo'])
        ->and($reply->text())->toBe('Hotovo')
        ->and(array_map(fn ($blok) => $blok instanceof OpaqueBlock ? $blok->json : $blok::class, $reply->content))
        ->toBe([$sVstupem, $prazdny, $sTextem, Text::class])
        ->and(Http::recorded()[1][0]->body())->toContain('"content":['.$sVstupem.','.$prazdny.','.$sTextem.',{');
});

it('prázdné objekty ve schématu nástroje i ve vstupu volání pošle jako objekty: tam, zpátky i do záznamu', function () {
    $schema = '{"type":"object","properties":{"shrnuti":{"type":"string"},"filtry":{"type":"object","properties":{}}},"required":["shrnuti"]}';
    $vstup = '{"shrnuti":"Kape baterie","filtry":{}}';
    Http::fakeSequence(BEDROCK_URL)
        ->push(sse(zastaveniEvents('tool_use', [
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'hledej', 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $vstup]],
            ['type' => 'content_block_stop', 'index' => 0],
        ])), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Hotovo.')), 200, ['Content-Type' => 'text/event-stream']);
    $prompt = fn (Message ...$zpravy) => new Prompt(system: '', messages: $zpravy, purpose: 'test', tools: [new Tool('hledej', 'Hledá.', $schema)]);

    $reply = odpovedBedrocku($prompt(Message::user('Ahoj')));
    odpovedBedrocku($prompt(Message::user('Ahoj'), Message::assistant($reply), Message::toolResults(new ToolResult('toolu_01', 'nic'))));

    $odeslano = Http::recorded()->map(fn (array $pair) => $pair[0]->body())->values();
    $vZaznamu = DB::connection(Connections::RETENTION)->table('model_calls')->orderBy('created_at')->orderBy('id')->selectRaw(<<<'SQL'
        jsonb_typeof(request #> '{tools,0,input_schema,properties,filtry,properties}') as schema,
        jsonb_typeof(response #> '{content,0,input,filtry}') as vstup
        SQL)->first();

    expect($reply->toolCalls()[0]->input)->toBe(['shrnuti' => 'Kape baterie', 'filtry' => []])
        ->and($odeslano[0])->toContain('"input_schema":'.$schema)
        ->and($odeslano[1])->toContain('"input":'.$vstup)
        ->and((array) $vZaznamu)->toBe(['schema' => 'object', 'vstup' => 'object']);
});

it('událost v nečekaném tvaru vrátí jako ModelFailed, i když z ní vznikne chyba PHP (Error), ne výjimka', function () {
    // Začátek zprávy bez `usage.input_tokens`: SDK ji přijme, čtení počtu tokenů pak vyhodí Error.
    $udalosti = textTurnEvents('Dobrý den.');
    $udalosti[0]['message']['usage'] = ['output_tokens' => 1];
    Http::fake(streamResponse($udalosti));

    expect(fn () => odpovedBedrocku())->toThrow(fn (ModelFailed $e) => expect($e->getPrevious())->toBeInstanceOf(Error::class));
});

it('vstup volání nástroje, který není JSON objekt, vrátí jako ModelFailed', function () {
    Http::fake(streamResponse(zastaveniEvents('tool_use', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'hledej', 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '[1, 2]']],
        ['type' => 'content_block_stop', 'index' => 0],
    ])));

    expect(fn () => odpovedBedrocku())->toThrow(ModelFailed::class, 'Vstup nástroje musí být JSON objekt.');
});
