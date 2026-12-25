<?php

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Image;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\ChatCompletions\ChatTranslator;
use App\Domain\Ai\Internal\OpenAiResponses\OpenAiTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ModelFamily;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RecordedTransport;

/*
 * Kontraktový test překladačů (šev 3): skutečné překladače Anthropic Messages a OpenAI Responses
 * nad nahranými streamy (SSE) a očekávanými requesty (JSON) z `tests/Fixtures/Ai`; podvržený je
 * jen transport. Kanonický výsledek musí být pro oba formáty stejný, kromě obsahu neprůhledných
 * bloků a id volání, která vydává poskytovatel. Pole `Promptu` (strict, schéma odpovědi, úsilí,
 * přemýšlení, paralelní volání, stabilní prefix) skládají oba překladače a kodek je ukládá.
 */

const CONTRACT_MODEL = 'test-model';

/** Skutečné modely pro pole, která překladač mapuje podle modelu (přemýšlení). */
const OPTIONS_MODELS = [
    'anthropic-messages' => 'claude-haiku-5-5',
    'openai-responses' => 'gpt-6-luna',
];

function translator(string $format, string $model = CONTRACT_MODEL): Translator
{
    $images = new Images(Storage::disk('images'));

    return match ($format) {
        AnthropicTranslator::FORMAT => new AnthropicTranslator($model, 1024, $images),
        OpenAiTranslator::FORMAT => new OpenAiTranslator($model, 1024, $images),
        ChatTranslator::FORMAT => new ChatTranslator($model, 1024, $images),
        default => throw new InvalidArgumentException("Neznámý formát {$format}."),
    };
}

/**
 * Překladače providerů: každá konkrétní třída pod `Domain/Ai/Internal` v jakékoli hloubce
 * a s jakýmkoli jménem, která implementuje {@see Translator} (review #375 L3).
 *
 * @return list<class-string<Translator>>
 */
function internalTranslators(): array
{
    $root = app_path('Domain/Ai/Internal');
    $translators = [];

    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $class = 'App\\Domain\\Ai\\Internal\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -strlen('.php')));
        if ($file->getExtension() === 'php' && is_subclass_of($class, Translator::class) && (new ReflectionClass($class))->isInstantiable()) {
            $translators[] = $class;
        }
    }

    return $translators;
}

/**
 * Zavolá model přes skutečný překladač a transport, který přehraje nahraný stream.
 *
 * @return array{reply: Reply, events: list<array<string, string|int>>, transport: RecordedTransport}
 */
function replayed(string $format, string $scenario, ?Prompt $prompt = null): array
{
    $transport = RecordedTransport::fixture($format, $scenario);
    $model = new ProviderModel('Test', translator($format), $transport);
    $events = [];

    $reply = $model->reply($prompt ?? new Prompt('', [Message::user('Ahoj')], 'test'), function (Event $event) use (&$events) {
        $events[] = $event->payload();
    });

    return ['reply' => $reply, 'events' => $events, 'transport' => $transport];
}

/**
 * Kanonická odpověď bez toho, co se mezi formáty smí lišit: id volání (nahrazené pořadím)
 * a obsah a formát neprůhledných bloků.
 *
 * @return array<string, mixed>
 */
function comparable(Reply $reply): array
{
    $canonical = json_decode(Codec::toCanonical($reply), true);
    $calls = 0;

    foreach ($canonical['content'] as &$block) {
        if ($block['kind'] === 'tool_call') {
            $block['id'] = 'call-'.$calls++;
        } elseif ($block['kind'] === 'opaque') {
            unset($block['data'], $block['format']);
        }
    }

    return $canonical;
}

beforeEach(function () {
    Storage::fake('images')->put('zakazky/baterie.png', 'PNGDATA');
});

it('anotace přežijí obnovu a kopie promptu, request poskytovateli je bajt po bajtu stejný', function (string $format) {
    $annotations = (object) ['trace' => 'jen pro obnovu'];
    $messages = [Message::user('Dotaz')];
    $plain = new Prompt('Systém', $messages, Prompt::PURPOSE_TURN);
    $annotated = new Prompt('Systém', $messages, Prompt::PURPOSE_TURN, annotations: $annotations);
    $restored = Codec::promptFromCanonical(Codec::toCanonical($annotated));
    $translator = translator($format);

    expect(Codec::promptFromCanonical(Codec::toCanonical($plain))->annotations)->toBeNull()
        ->and($restored->annotations)->toEqual($annotations)
        ->and($restored->withEffort(Effort::Low)->annotations)->toEqual($annotations)
        ->and($translator->request($restored)->body)->toBe($translator->request($plain)->body);
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT, ChatTranslator::FORMAT]);

it('odpověď z nahraného streamu je pro oba formáty kanonicky stejná a projde kodekem tam a zpět', function (string $scenario) {
    $anthropic = replayed(AnthropicTranslator::FORMAT, $scenario)['reply'];
    $openAi = replayed(OpenAiTranslator::FORMAT, $scenario)['reply'];

    expect(comparable($anthropic))->toBe(comparable($openAi));

    foreach ([$anthropic, $openAi] as $reply) {
        expect(Codec::replyFromCanonical(Codec::toCanonical($reply)))->toEqual($reply);
    }
})->with(['text', 'tool-call', 'two-tool-calls']);

it('složí volání nástroje s {} ve vstupu, neprůhledný blok s formátem a modelem a převede spotřebu', function (string $format, string $opaqueType) {
    $reply = replayed($format, 'tool-call')['reply'];

    [$opaque, $text, $call] = $reply->content;

    expect($reply->stopReason)->toBe(StopReason::ToolCall)
        ->and($opaque)->toBeInstanceOf(OpaqueBlock::class)
        ->and([$opaque->format, $opaque->model])->toBe([$format, CONTRACT_MODEL])
        ->and(json_decode($opaque->json)->type)->toBe($opaqueType)
        ->and($text)->toEqual(new Text('Dobrý den, jsem Bára, AI asistentka. Cenu vám potvrdí pan Hájek.'))
        ->and($call)->toBeInstanceOf(ToolCall::class)
        ->and($call->input)->toBe(['summary' => 'Kape baterie', 'filters' => []])
        ->and(Codec::toCanonical($reply))->toContain('"input":{"summary":"Kape baterie","filters":{}}')
        // OpenAI počítá cache čtení do vstupních tokenů, doména mimo ně.
        ->and($reply->usage)->toEqual(new Usage(inputTokens: 1200, outputTokens: 85, cacheReadTokens: 800));
})->with([
    'Anthropic Messages' => [AnthropicTranslator::FORMAT, 'thinking'],
    'OpenAI Responses' => [OpenAiTranslator::FORMAT, 'reasoning'],
]);

it('streamuje stejné události portu z obou formátů', function () {
    $withoutId = fn (array $events) => array_map(fn (array $event) => array_diff_key($event, ['tool_call_id' => true]), $events);
    $anthropic = replayed(AnthropicTranslator::FORMAT, 'tool-call')['events'];

    expect($withoutId($anthropic))->toBe($withoutId(replayed(OpenAiTranslator::FORMAT, 'tool-call')['events']))
        ->and($anthropic)->toBe([
            ['type' => 'text_delta', 'text' => 'Dobrý den, jsem Bára, AI asistentka. '],
            ['type' => 'text_delta', 'text' => 'Cenu vám potvrdí pan Hájek.'],
            ['type' => 'tool_call_start', 'tool_call_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'index' => 2, 'name' => 'hand_to_tradesman'],
            ['type' => 'tool_call_delta', 'index' => 2, 'partial_json' => '{"summary": "Kape baterie", '],
            ['type' => 'tool_call_delta', 'index' => 2, 'partial_json' => '"filters": {}}'],
            ['type' => 'tool_call_end', 'index' => 2],
        ]);
});

it('skládá volání nástrojů podle index, i když id přijde jen v prvním kousku a kousky se střídají', function () {
    ['reply' => $reply, 'events' => $events] = replayed(OpenAiTranslator::FORMAT, 'two-tool-calls');

    expect(array_map(fn (ToolCall $call) => [$call->id, $call->name, $call->inputJson], $reply->toolCalls()))->toBe([
        ['call_A1b2C3d4E5f6G7h8', 'find_customer', '{}'],
        ['call_H8g7F6e5D4c3B2a1', 'search_price_list', '{"query":"baterie","filters":{}}'],
    ])->and(array_column($events, 'type'))->toBe([
        'tool_call_start', 'tool_call_start', 'tool_call_delta', 'tool_call_delta', 'tool_call_delta', 'tool_call_end', 'tool_call_end',
    ]);
});

it('složí request ve tvaru API: výsledek i chyba nástroje, obrázek z úložiště, jen neprůhledné bloky vlastního formátu', function (string $format) {
    $prompt = new Prompt(
        system: 'Jsi Bára, AI asistentka instalatéra.',
        messages: [
            new Message(Role::User, [new Text('Kolik stojí tahle baterie?'), new Image('image/png', 'zakazky/baterie.png', hash('sha256', 'PNGDATA'))]),
            new Message(Role::Assistant, [
                new OpaqueBlock('{"type":"thinking","thinking":"Hledám v ceníku.","signature":"sig-1"}', AnthropicTranslator::FORMAT, CONTRACT_MODEL),
                new OpaqueBlock('{"type":"reasoning","id":"rs_1","summary":[],"encrypted_content":"gAAAAABoobLE"}', OpenAiTranslator::FORMAT, CONTRACT_MODEL),
                new Text('Podívám se do ceníku.'),
                new ToolCall('call_1', 'find_customer', '{}'),
                new ToolCall('call_2', 'search_price_list', '{"query":"baterie","filters":{}}'),
            ]),
            Message::toolResults(new ToolResult('call_1', 'Zákaznice Jana Nováková.'), new ToolResult('call_2', 'Ceník tuhle položku nemá.', isError: true)),
        ],
        purpose: 'test',
        tools: [new Tool('search_price_list', 'Hledá v ceníku.', '{"type":"object","properties":{"query":{"type":"string"},"filters":{"type":"object","properties":{}}},"required":["query"],"additionalProperties":false}')],
        effort: Effort::Low,
    );

    $sent = replayed($format, 'text', $prompt)['transport']->sent;

    // Bez asociativních polí: `{}` a `[]` se v porovnání liší.
    expect($sent)->toHaveCount(1)
        ->and(json_decode($sent[0]->body))->toEqual(json_decode((string) file_get_contents(base_path("tests/Fixtures/Ai/{$format}/request.json"))));
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT]);

it('neprůhledný blok pošle beze změny i po změně modelu, blok jiného formátu vynechá', function (string $format, string $producedBy) {
    // Co cílový model číst neumí, zahodí API samo (Anthropic: Preserving thinking blocks).
    $blocks = [
        AnthropicTranslator::FORMAT => '{"type":"thinking","thinking":"","signature":"sig-haiku"}',
        OpenAiTranslator::FORMAT => '{"type":"reasoning","id":"rs_luna","summary":[],"encrypted_content":"gAAAAABoobLE"}',
    ];
    $prompt = new Prompt('', [
        Message::user('Kolik stojí baterie?'),
        new Message(Role::Assistant, [
            ...array_map(fn (string $json, string $blockFormat) => new OpaqueBlock($json, $blockFormat, $producedBy), $blocks, array_keys($blocks)),
            new Text('Podívám se.'),
        ]),
        Message::user('Děkuji.'),
    ], 'test');

    $sent = json_decode(replayed($format, 'text', $prompt)['transport']->sent[0]->body, true);
    $assistant = $format === AnthropicTranslator::FORMAT ? $sent['messages'][1]['content'] : $sent['input'];

    expect($producedBy)->not->toBe(CONTRACT_MODEL)
        ->and($assistant)->toContain(json_decode($blocks[$format], true))
        ->and(json_encode($sent))->not->toContain($format === AnthropicTranslator::FORMAT ? 'rs_luna' : 'sig-haiku');
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT])->with([
    'jiný model (přechod Sonnet → Haiku)' => 'claude-sonnet-5-5',
    'jiná verze Haiku' => 'claude-haiku-4-5',
]);

it('obrázek, který neodpovídá otisku, nepošle', function (string $format) {
    $prompt = new Prompt('', [new Message(Role::User, [new Image('image/png', 'zakazky/baterie.png', str_repeat('0', 64))])], 'test');

    expect(fn () => replayed($format, 'text', $prompt))->toThrow(ModelFailed::class, 'neodpovídá otisku');
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT]);

/**
 * Prompt se všemi poli, která překladač mapuje na parametry API.
 */
function optionsPrompt(): Prompt
{
    return new Prompt(
        system: 'Zákazník: Jana Nováková.',
        messages: [Message::user('Kolik stojí výměna baterie?')],
        purpose: 'test',
        tools: [
            new Tool('reply_customer', 'Odpoví zákazníkovi.', '{"type":"object","properties":{"text":{"type":"string"},"price_item_id":{"type":["string","null"]}},"required":["text","price_item_id"],"additionalProperties":false}', strict: true),
            new Tool('search_price_list', 'Hledá v ceníku.', '{"type":"object","properties":{"query":{"type":"string"}},"required":["query"],"additionalProperties":false}'),
        ],
        outputSchema: new OutputSchema('summary', '{"type":"object","properties":{"summary":{"type":"string"}},"required":["summary"],"additionalProperties":false}'),
        effort: Effort::High,
        thinking: Thinking::Minimal,
        parallelToolCalls: false,
        stablePrefix: [PrefixSegment::short('Jsi Bára, AI asistentka.'), PrefixSegment::long('Firma: Hájek instalace.')],
    );
}

/**
 * Tělo requestu, jak ho překladač složí (bez asociativních polí).
 */
function requestBody(string $format, Prompt $prompt, ?string $model = null): stdClass
{
    return json_decode(translator($format, $model ?? OPTIONS_MODELS[$format])->request($prompt)->body);
}

it('složí strict nástroj, schéma odpovědi, úsilí, přemýšlení, paralelní volání a stabilní prefix ve tvaru API', function (string $format) {
    $body = requestBody($format, optionsPrompt());
    $expected = json_decode((string) file_get_contents(base_path("tests/Fixtures/Ai/{$format}/request-options.json")));

    // Klíč cache je otisk nástrojů a prefixu; jeho stabilitu ověřuje test níže.
    if (isset($expected->prompt_cache_key)) {
        expect($body->prompt_cache_key)->toMatch('/^[0-9a-f]{32}$/');
        $expected->prompt_cache_key = $body->prompt_cache_key;
    }

    expect($body)->toEqual($expected);
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT]);

it('kodek pole Promptu uloží a přečte beze změny', function () {
    $prompt = optionsPrompt();
    $request = json_decode(Codec::toCanonical($prompt), true);

    expect(Codec::promptFromCanonical(Codec::toCanonical($prompt)))->toEqual($prompt)
        ->and($request)->toMatchArray([
            'effort' => 'high',
            'thinking' => 'minimal',
            'parallel_calls' => false,
            'stable_prefix' => [
                ['text' => 'Jsi Bára, AI asistentka.', 'lifetime' => 'short'],
                ['text' => 'Firma: Hájek instalace.', 'lifetime' => 'long'],
            ],
        ])
        ->and($request['output_schema']['name'])->toBe('summary')
        ->and(array_column($request['tools'], 'strict'))->toBe([true, false]);
});

it('OpenAI vypne paralelní volání, kdykoli je v requestu strict nástroj; Anthropic ne', function () {
    $tools = optionsPrompt()->tools;
    $prompt = fn (array $tools) => new Prompt('', [Message::user('Ahoj')], 'test', tools: $tools);

    expect(requestBody(OpenAiTranslator::FORMAT, $prompt($tools))->parallel_tool_calls)->toBeFalse()
        ->and(requestBody(OpenAiTranslator::FORMAT, $prompt([$tools[1]]))->parallel_tool_calls)->toBeTrue()
        ->and(requestBody(AnthropicTranslator::FORMAT, $prompt($tools)))->not->toHaveProperty('tool_choice');
});

it('stabilní prefix: bez něj žádná cache, breakpoint jen na posledních čtyřech segmentech, klíč OpenAI podle prefixu', function () {
    $prompt = fn (array $prefix) => new Prompt('Zákazník: Jana.', [Message::user('Ahoj')], 'test', stablePrefix: $prefix);
    $segments = fn (string ...$texts) => array_map(PrefixSegment::short(...), $texts);
    $cached = fn (array $prefix) => array_map(fn (stdClass $block) => isset($block->cache_control), requestBody(AnthropicTranslator::FORMAT, $prompt($prefix))->system);
    $key = fn (array $prefix) => requestBody(OpenAiTranslator::FORMAT, $prompt($prefix))->prompt_cache_key;

    expect(requestBody(AnthropicTranslator::FORMAT, $prompt([]))->system)->toBe('Zákazník: Jana.')
        ->and(requestBody(OpenAiTranslator::FORMAT, $prompt([])))->not->toHaveProperty('prompt_cache_key')
        ->and($cached($segments('a', 'b', 'c', 'd', 'e')))->toBe([false, true, true, true, true, false])
        ->and($key($segments('a', 'b')))->toBe($key($segments('a', 'b')))
        ->and($key($segments('a', 'b')))->not->toBe($key($segments('a', 'c')));
});

it('životnost segmentu: delší cache před kratší, krátká bez ttl a jen do čtyř breakpointů', function () {
    $prompt = fn (array $prefix) => new Prompt('Zákazník: Jana.', [Message::user('Ahoj')], 'test', stablePrefix: $prefix);
    $controls = fn (array $prefix) => array_map(
        fn (stdClass $block) => isset($block->cache_control) ? (array) $block->cache_control : null,
        requestBody(AnthropicTranslator::FORMAT, $prompt($prefix))->system,
    );

    expect($controls([PrefixSegment::short('Jsi Bára, AI asistentka.'), PrefixSegment::long('Firma: Hájek instalace.')]))
        // API vyžaduje delší cache před kratší, takže krátký segment před vrstvou firmy se
        // cachuje také na hodinu; zůstane samostatným čtecím bodem.
        ->toBe([['type' => 'ephemeral', 'ttl' => '1h'], ['type' => 'ephemeral', 'ttl' => '1h'], null])
        ->and($controls([PrefixSegment::long('Firma: Hájek instalace.'), PrefixSegment::short('Scénář: výloha.')]))
        ->toBe([['type' => 'ephemeral', 'ttl' => '1h'], ['type' => 'ephemeral'], null])
        ->and($controls([PrefixSegment::short('Scénář: výloha.')]))
        ->toBe([['type' => 'ephemeral'], null])
        // Dlouhý segment mimo poslední čtyři breakpointy cache nemá; životnost neošidí limit.
        ->and($controls([
            PrefixSegment::long('a'), PrefixSegment::short('b'), PrefixSegment::short('c'),
            PrefixSegment::short('d'), PrefixSegment::short('e'),
        ]))->toBe([null, ['type' => 'ephemeral'], ['type' => 'ephemeral'], ['type' => 'ephemeral'], ['type' => 'ephemeral'], null])
        // OpenAI dlouhou retenci zatím nemapuje, do klíče cache životnost nepatří.
        ->and(requestBody(OpenAiTranslator::FORMAT, $prompt([PrefixSegment::long('a')]))->prompt_cache_key)
        ->toBe(requestBody(OpenAiTranslator::FORMAT, $prompt([PrefixSegment::short('a')]))->prompt_cache_key);
});

it('TTL breakpointů v requestu nikdy nerostou zleva doprava (1h musí být před 5min)', function () {
    $prompt = fn (array $prefix) => new Prompt('Zákazník: Jana.', [Message::user('Ahoj')], 'test', stablePrefix: $prefix);
    $levels = fn (array $prefix) => array_values(array_map(
        fn (stdClass $block) => ($block->cache_control->ttl ?? null) === '1h' ? 2 : 1,
        array_filter(requestBody(AnthropicTranslator::FORMAT, $prompt($prefix))->system, fn (stdClass $block) => isset($block->cache_control)),
    ));
    $permute = function (array $items) use (&$permute): array {
        if (count($items) <= 1) {
            return [$items];
        }

        $permutations = [];
        foreach ($items as $index => $item) {
            $rest = $items;
            unset($rest[$index]);
            foreach ($permute(array_values($rest)) as $tail) {
                $permutations[] = [$item, ...$tail];
            }
        }

        return $permutations;
    };

    $seen = [];
    $violations = [];

    foreach ($permute([PrefixSegment::short('a'), PrefixSegment::long('b'), PrefixSegment::short('c')]) as $prefix) {
        $values = $levels($prefix);
        $sorted = $values;
        rsort($sorted);
        $seen[implode('', $values)] = true;

        if ($values !== $sorted) {
            $violations[] = $values;
        }
    }

    expect($violations)->toBe([])
        // Test není prázdný: objeví se obě životnosti i jejich pořadí.
        ->and($seen)->toHaveKeys(['211', '221']);
});

it('přemýšlení mimo možnosti modelu odmítne před odesláním requestu i v dotazu na schopnosti', function (string $format, string $model, Thinking $thinking, ?Effort $effort) {
    $transport = RecordedTransport::fixture($format, 'text');
    $adapter = new ProviderModel('Test', translator($format, $model), $transport);
    $prompt = new Prompt('', [Message::user('Ahoj')], 'test', effort: $effort, thinking: $thinking);

    expect(fn () => $adapter->reply($prompt))->toThrow(ModelFailed::class, 'neumí přemýšlení')
        ->and(fn () => $adapter->assertSupports($thinking, $effort))->toThrow(ModelFailed::class, 'neumí přemýšlení')
        ->and($transport->sent)->toBe([]);
})->with([
    'Sonnet 5.5 přemýšlení nevypne' => [AnthropicTranslator::FORMAT, 'claude-sonnet-5-5', Thinking::Off, null],
    'Opus 5.5 umí jen adaptive' => [AnthropicTranslator::FORMAT, 'claude-opus-5-5', Thinking::Off, null],
    'Haiku 5.5 bez přemýšlení jen do úsilí high' => [AnthropicTranslator::FORMAT, 'claude-haiku-5-5', Thinking::Off, Effort::Xhigh],
    'Sonnet 5.5 between_tools jen do úsilí high' => [AnthropicTranslator::FORMAT, 'claude-sonnet-5-5', Thinking::Minimal, Effort::Max],
    'neznámý model jen adaptive' => [AnthropicTranslator::FORMAT, CONTRACT_MODEL, Thinking::Minimal, null],
    'GPT-6 Astra neumí none' => [OpenAiTranslator::FORMAT, 'gpt-6-astra', Thinking::Off, null],
    'neznámý model OpenAI jen adaptive' => [OpenAiTranslator::FORMAT, CONTRACT_MODEL, Thinking::Minimal, null],
]);

it('kombinaci, kterou model umí, dotaz na schopnosti pustí', function (string $format, string $model, Thinking $thinking, ?Effort $effort) {
    expect(fn () => translator($format, $model)->assertSupports($thinking, $effort))->not->toThrow(ModelFailed::class);
})->with([
    'Haiku 5.5 bez přemýšlení s úsilím high' => [AnthropicTranslator::FORMAT, 'claude-haiku-5-5', Thinking::Off, Effort::High],
    'Opus 5.5 minimal' => [AnthropicTranslator::FORMAT, 'claude-opus-5-5', Thinking::Minimal, Effort::Max],
    'neznámý model adaptive' => [OpenAiTranslator::FORMAT, CONTRACT_MODEL, Thinking::Adaptive, Effort::Max],
    'GPT-6.1 Sol minimal' => [OpenAiTranslator::FORMAT, 'gpt-6.1-sol', Thinking::Minimal, null],
]);

it('adaptivní přemýšlení s jakýmkoli úsilím pustí každý překladač u každého modelu, i neznámého (invariant portu)', function () {
    // Start aplikace na tom rozlišuje chybu konfigurace od režimu, který model neumí (review #373 L3).
    $formats = array_map(fn (string $class) => $class::FORMAT, internalTranslators());
    $models = [CONTRACT_MODEL, 'claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5', 'gpt-6-luna', 'gpt-6-astra', 'gpt-6.1-sol'];

    // Test není prázdný a nový překladač ho shodí, dokud ho autor do `translator()` nepřidá.
    expect($formats)->toEqualCanonicalizing([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT, ChatTranslator::FORMAT]);
    foreach ($formats as $format) {
        foreach ($models as $model) {
            foreach ([null, ...Effort::cases()] as $effort) {
                expect(fn () => translator($format, $model)->assertSupports(Thinking::Adaptive, $effort))->not->toThrow(ModelFailed::class);
            }
        }
    }
});

it('přemýšlení přeloží podle modelu na nejméně, co model dovolí', function (string $format, string $model, Thinking $thinking, mixed $expected) {
    $body = requestBody($format, new Prompt('', [Message::user('Ahoj')], 'test', thinking: $thinking), $model);

    expect($format === AnthropicTranslator::FORMAT ? $body->thinking : $body->reasoning)->toEqual((object) $expected);
})->with([
    'Haiku 5.5 off' => [AnthropicTranslator::FORMAT, 'claude-haiku-5-5', Thinking::Off, ['type' => 'disabled']],
    'Sonnet 5.5 minimal' => [AnthropicTranslator::FORMAT, 'claude-sonnet-5-5', Thinking::Minimal, ['type' => 'between_tools']],
    'Opus 5.5 minimal' => [AnthropicTranslator::FORMAT, 'claude-opus-5-5', Thinking::Minimal, ['type' => 'adaptive']],
    'GPT-6 Luna off' => [OpenAiTranslator::FORMAT, 'gpt-6-luna', Thinking::Off, ['effort' => 'none']],
    'GPT-6 Astra minimal' => [OpenAiTranslator::FORMAT, 'gpt-6-astra', Thinking::Minimal, ['effort' => 'low']],
]);

it('tabulka rodin určuje jen omezené přemýšlení; adaptive je chyba volajícího, ne modelu', function () {
    $families = ['claude-haiku-5-5' => ['off' => 'disabled', 'minimal' => 'disabled']];

    expect(ModelFamily::limitedThinking('eu.anthropic.claude-haiku-5-5', Thinking::Minimal, $families))->toBe('disabled')
        ->and(fn () => ModelFamily::limitedThinking('claude-haiku-5-5', Thinking::Adaptive, $families))->toThrow(LogicException::class)
        ->and(fn () => ModelFamily::limitedThinking('gpt-7', Thinking::Off, $families))->toThrow(ModelFailed::class, 'neumí přemýšlení `off`');
});
