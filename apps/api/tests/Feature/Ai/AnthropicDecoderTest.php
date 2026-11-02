<?php

use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RecordedTransport;

/*
 * Dekodér Anthropic Messages (SSE → kanonická odpověď) se skutečným překladačem, bez sítě
 * a bez záznamu volání. Transport přehraje stream nahraný v `tests/Fixtures/Ai/anthropic-messages`
 * nebo složený z událostí a zapamatuje si odeslané requesty (kolo tam a zpátky).
 */

const ANTHROPIC_MODEL = 'eu.anthropic.claude-haiku-5-5';

function anthropicModel(RecordedTransport $transport): ProviderModel
{
    return new ProviderModel('Bedrock', new AnthropicTranslator(ANTHROPIC_MODEL, 1024, new Images(Storage::fake('images'))), $transport);
}

/**
 * Prompt, který mohl zapsat hodinovou cache (segment firmy).
 */
function longCachePrompt(): Prompt
{
    return new Prompt(
        system: 'Zákazník: Jana.',
        messages: [Message::user('Ahoj')],
        purpose: 'test',
        stablePrefix: [PrefixSegment::short('Jsi Bára, AI asistentka.'), PrefixSegment::long('Firma: Hájek instalace.')],
    );
}

/**
 * Odpověď ze streamu: nahraného (scénář z fixtures) nebo složeného z událostí.
 *
 * @param  string|list<array<string, mixed>>  $stream
 */
function decodeStream(string|array $stream, ?Closure $onEvent = null, ?Prompt $prompt = null): Reply
{
    $sse = is_string($stream) ? RecordedTransport::read(AnthropicTranslator::FORMAT, $stream) : sse($stream);

    return anthropicModel(new RecordedTransport($sse))->reply($prompt ?? handOverPrompt(), $onEvent);
}

/**
 * Odpověď ze streamu a request, který z ní překladač složí v dalším kole.
 *
 * @param  string|list<array<string, mixed>>  $stream
 * @return array{0: Reply, 1: stdClass} odpověď a tělo druhého requestu
 */
function decodeAndSendBack(string|array $stream): array
{
    $first = is_string($stream) ? RecordedTransport::read(AnthropicTranslator::FORMAT, $stream) : sse($stream);
    $transport = new RecordedTransport($first, sse(textTurnEvents('Dál.')));
    $model = anthropicModel($transport);

    $reply = $model->reply(handOverPrompt());
    $model->reply(handOverPrompt([Message::user('Ahoj'), Message::assistant($reply), Message::user('A dál?')]));

    return [$reply, json_decode($transport->sent[1]->body)];
}

/**
 * Příjemce událostí, který sbírá kousky textu do `$texts`.
 *
 * @param  list<string>  $texts
 */
function collectTexts(array &$texts): Closure
{
    return function (Event $event) use (&$texts) {
        if ($event instanceof TextDelta) {
            $texts[] = $event->text;
        }
    };
}

/**
 * @return list<array<string, mixed>>
 */
function textBlockEvents(int $index, string $text): array
{
    return [
        ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => $index],
    ];
}

/**
 * Začátek volání nástroje a kousky vstupu, bez konce bloku.
 *
 * @return list<array<string, mixed>>
 */
function toolUseEvents(int $index, string $id, string ...$inputPieces): array
{
    return [
        ['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $id, 'name' => 'preda_remeslnikovi', 'input' => (object) []]],
        ...array_map(fn (string $piece) => ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $piece]], $inputPieces),
    ];
}

it('pošle odpověď s přemýšlením a výsledek nástroje zpátky beze změny', function () {
    $transport = new RecordedTransport(RecordedTransport::read(AnthropicTranslator::FORMAT, 'tool-call'), sse(textTurnEvents('Předáno, ozve se vám.')));
    $model = anthropicModel($transport);

    $reply = $model->reply(handOverPrompt());
    $final = $model->reply(handOverPrompt([
        ...handOverPrompt()->messages,
        Message::assistant($reply),
        Message::toolResults(new ToolResult('toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'předáno')),
    ]));
    $sent = json_decode($transport->sent[1]->body, true);

    expect($final->text())->toBe('Předáno, ozve se vám.')
        ->and($sent['messages'][1])->toEqual(['role' => 'assistant', 'content' => [
            ['type' => 'thinking', 'thinking' => 'Zákazník chce cenu, kterou ceník nemá.', 'signature' => 'EqQBCgIYAhIM1gbcDa9GJwZA2b3hGgxBdjrkzLoky3dl1pkiMOYds'],
            ['type' => 'text', 'text' => 'Dobrý den, jsem Bára, AI asistentka. Cenu vám potvrdí pan Hájek.'],
            ['type' => 'tool_use', 'id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'name' => 'preda_remeslnikovi', 'input' => ['shrnuti' => 'Kape baterie', 'filtry' => []]],
        ]])
        ->and($sent['messages'][2])->toEqual(['role' => 'user', 'content' => [
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => 'předáno', 'is_error' => false],
        ]]);
});

it('přemýšlení Haiku 5.5 bez zobrazení (display omitted): prázdný text a podpis, nestreamuje se, zpátky jde beze změny', function () {
    $texts = [];
    $reply = decodeStream('thinking-omitted', collectTexts($texts));
    [, $sent] = decodeAndSendBack('thinking-omitted');
    $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'EuYBCkQYAiJAgCs1le6/Pol5Z4/JMomVOouGrWdhYNsH3ukzUECbB6iWrSQtsQuRHJID6lWV'];

    expect($texts)->toBe(['Výměna baterie stojí podle ceníku ', '1 200 Kč.'])
        ->and($reply->stopReason)->toBe(StopReason::EndTurn)
        ->and($reply->content[0])->toBeInstanceOf(OpaqueBlock::class)
        ->and(json_decode($reply->content[0]->json, true))->toBe($thinking)
        ->and([$reply->content[0]->format, $reply->content[0]->model])->toBe([AnthropicTranslator::FORMAT, ANTHROPIC_MODEL])
        ->and($reply->content[1])->toEqual(new Text('Výměna baterie stojí podle ceníku 1 200 Kč.'))
        ->and((array) $sent->messages[1]->content[0])->toBe($thinking);
});

it('událost error uprostřed streamu vrátí jako ModelFailed se zprávou poskytovatele', function () {
    $texts = [];
    $collect = collectTexts($texts);

    expect(fn () => decodeStream('error-mid-stream', $collect))->toThrow(ModelFailed::class, 'Bedrock: Overloaded')
        ->and($texts)->toBe(['Dobrý den, ']);
});

it('odmítnutí (refusal) vrátí jako odpověď s důvodem Refused, ne jako selhání', function () {
    Log::spy();

    $reply = decodeStream('refusal');

    // Rozpracovaný text zůstane v záznamu; že neplatí, říká důvod zastavení (zálohu řeší #104).
    expect($reply->stopReason)->toBe(StopReason::Refused)
        ->and($reply->text())->toBe('Tohle vám ')
        ->and($reply->usage->outputTokens)->toBe(3);
    Log::shouldNotHaveReceived('warning');
});

it('došlé kontextové okno vrátí odpověď s důvodem, ne selhání', function () {
    $reply = decodeStream(stoppedEvents('model_context_window_exceeded', textBlockEvents(0, 'Část odpovědi')));

    expect($reply->stopReason)->toBe(StopReason::ContextExceeded)
        ->and($reply->text())->toBe('Část odpovědi');
});

it('zápis do cache rozdělí podle životnosti z usage.cache_creation', function () {
    $start = ['type' => 'message_start', 'message' => [
        'id' => 'msg_3', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'content' => [],
        'stop_reason' => null, 'stop_sequence' => null,
        // Usage z dokumentace Anthropicu k hodinové cache.
        'usage' => [
            'input_tokens' => 2048,
            'output_tokens' => 1,
            'cache_read_input_tokens' => 1800,
            'cache_creation_input_tokens' => 248,
            'cache_creation' => ['ephemeral_5m_input_tokens' => 148, 'ephemeral_1h_input_tokens' => 100],
        ],
    ]];
    $end = ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 503]];

    expect(decodeStream([$start, ...textBlockEvents(0, 'Hotovo.'), $end, ['type' => 'message_stop']])->usage)
        ->toEqual(new Usage(2048, 503, 1800, 148, 100));
});

it('součet zápisu bez rozpadu patří cache, kterou request mohl zapsat', function () {
    $events = stoppedEvents('end_turn', textBlockEvents(0, 'Hotovo.'));
    $events[0]['message']['usage']['cache_creation_input_tokens'] = 42;

    expect(decodeStream($events)->usage)->toEqual(new Usage(10, 5, 0, 42, 0))
        ->and(decodeStream($events, prompt: longCachePrompt())->usage)->toEqual(new Usage(10, 5, 0, 0, 42));
});

it('neúplný rozpad zápisu doplní do hodinové cache, když ji request mohl zapsat', function () {
    $events = stoppedEvents('end_turn', textBlockEvents(0, 'Hotovo.'));
    $events[0]['message']['usage']['cache_creation_input_tokens'] = 100;
    $events[0]['message']['usage']['cache_creation'] = ['ephemeral_5m_input_tokens' => 20];

    expect(decodeStream($events)->usage)->toEqual(new Usage(10, 5, 0, 100, 0))
        ->and(decodeStream($events, prompt: longCachePrompt())->usage)->toEqual(new Usage(10, 5, 0, 20, 80));
});

it('kumulativní součet zápisu z message_delta bez rozpadu se připočte', function () {
    $events = stoppedEvents('end_turn', textBlockEvents(0, 'Hotovo.'));
    $events[0]['message']['usage']['cache_creation_input_tokens'] = 100;
    $events[0]['message']['usage']['cache_creation'] = ['ephemeral_5m_input_tokens' => 100];
    $events[array_key_last($events) - 1]['usage']['cache_creation_input_tokens'] = 150;

    expect(decodeStream($events)->usage)->toEqual(new Usage(10, 5, 0, 150, 0))
        ->and(decodeStream($events, prompt: longCachePrompt())->usage)->toEqual(new Usage(10, 5, 0, 100, 50));
});

it('důvod zastavení převede na doménový; neznámý na Unknown', function (string $api, StopReason $domain) {
    expect(decodeStream(stoppedEvents($api, textBlockEvents(0, 'Hotovo')))->stopReason)->toBe($domain);
})->with([
    'end_turn' => ['end_turn', StopReason::EndTurn],
    'stop_sequence' => ['stop_sequence', StopReason::EndTurn],
    'max_tokens' => ['max_tokens', StopReason::MaxTokens],
    'refusal' => ['refusal', StopReason::Refused],
    'pause_turn' => ['pause_turn', StopReason::Unknown],
    'neznámý' => ['neco_noveho', StopReason::Unknown],
]);

it('useknuté volání nástroje na max_tokens nevrátí, odpověď skončí s MaxTokens', function () {
    $reply = decodeStream(stoppedEvents('max_tokens', [...textBlockEvents(0, 'Předám to.'), ...toolUseEvents(1, 'toolu_02', '{"shrnuti": "Kap')]));

    expect($reply->stopReason)->toBe(StopReason::MaxTokens)
        ->and($reply->toolCalls())->toBe([])
        ->and($reply->text())->toBe('Předám to.');
});

it('prázdný textový blok v odpovědi nenechá', function () {
    $reply = decodeStream(stoppedEvents('tool_use', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_stop', 'index' => 0],
        ...toolUseEvents(1, 'toolu_03', '{"shrnuti": "x"}'),
        ['type' => 'content_block_stop', 'index' => 1],
    ]));

    expect($reply->content)->toHaveCount(1)
        ->and($reply->toolCalls()[0]->id)->toBe('toolu_03');
});

it('nedokončené volání nástroje nevrátí ani u jiného useknutí než max_tokens', function (string $reason) {
    expect(decodeStream(stoppedEvents($reason, toolUseEvents(0, 'toolu_04', '{"shrnuti": "Kap')))->toolCalls())->toBe([]);
})->with(['model_context_window_exceeded', 'refusal', 'neco_noveho']);

it('volání nástroje bez vstupu u useknutí nevrátí', function () {
    expect(decodeStream(stoppedEvents('max_tokens', toolUseEvents(0, 'toolu_05')))->toolCalls())->toBe([]);
});

it('useknuté přemýšlení bez podpisu nevrátí', function () {
    expect(decodeStream(stoppedEvents('max_tokens', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Zvažuji…']],
    ]))->content)->toBe([]);
});

it('blok neznámého typu nezahodí odpověď: vrátí ho beze změny a v dalším kole ho tak pošle zpátky', function () {
    $unknown = ['type' => 'novy_blok', 'id' => 'nb_1', 'obsah' => ['klic' => 'hodnota']];

    [$reply, $sent] = decodeAndSendBack(stoppedEvents('end_turn', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => $unknown],
        ['type' => 'content_block_stop', 'index' => 0],
        ...textBlockEvents(1, 'Hotovo'),
    ]));

    expect($reply->text())->toBe('Hotovo')
        ->and($reply->content[0])->toBeInstanceOf(OpaqueBlock::class)
        ->and(json_decode($reply->content[0]->json, true))->toEqual($unknown)
        ->and(json_decode((string) json_encode($sent->messages[1]->content[0]), true))->toEqual($unknown);
});

it('neznámý blok s deltami drží surový: vstup z delt i prázdné objekty pošle v dalším kole beze změny', function () {
    $withInput = '{"type":"server_tool_use","id":"srv_1","name":"hledani","input":{"dotaz":"baterie","filtry":{},"seznam":[]}}';
    $empty = '{"type":"server_tool_use","id":"srv_2","name":"hledani","input":{}}';
    $withText = '{"type":"novy_blok","text":"skryte"}';
    $stream = stoppedEvents('end_turn', [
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
        ...textBlockEvents(3, 'Hotovo'),
    ]);
    $texts = [];

    $reply = decodeStream($stream, collectTexts($texts));
    [, $sent] = decodeAndSendBack($stream);

    expect($texts)->toBe(['Hotovo'])
        ->and(array_map(fn ($block) => $block instanceof OpaqueBlock ? $block->json : $block::class, $reply->content))
        ->toBe([$withInput, $empty, $withText, Text::class])
        ->and(json_encode($sent->messages[1]->content))->toStartWith('['.$withInput.','.$empty.','.$withText.',{');
});

it('událost v nečekaném tvaru vrátí jako ModelFailed', function () {
    // Začátek zprávy bez `usage.input_tokens`.
    $events = textTurnEvents('Dobrý den.');
    $events[0]['message']['usage'] = ['output_tokens' => 1];

    expect(fn () => decodeStream($events))->toThrow(ModelFailed::class, 'Pole `input_tokens` chybí');
});

it('stream useknutý před koncem zprávy vrátí jako ModelFailed', function () {
    expect(fn () => decodeStream(array_slice(textTurnEvents('Dobrý den.'), 0, 3)))->toThrow(ModelFailed::class, 'stream skončil bez důvodu zastavení');
});

it('vstup volání nástroje, který není JSON objekt, vrátí jako ModelFailed', function () {
    expect(fn () => decodeStream(stoppedEvents('tool_use', [...toolUseEvents(0, 'toolu_01', '[1, 2]'), ['type' => 'content_block_stop', 'index' => 0]])))
        ->toThrow(ModelFailed::class, 'Vstup nástroje musí být JSON objekt.');
});
