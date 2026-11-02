<?php

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Image;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\OpenAiResponses\OpenAiTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Text;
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
 * bloků a id volání, která vydává poskytovatel.
 */

const CONTRACT_MODEL = 'test-model';

/**
 * Formát API => překladač nad úložištěm obrázků.
 *
 * @return array<string, Closure(Images): Translator>
 */
function translators(): array
{
    return [
        AnthropicTranslator::FORMAT => fn (Images $images) => new AnthropicTranslator(CONTRACT_MODEL, 1024, 'low', $images),
        OpenAiTranslator::FORMAT => fn (Images $images) => new OpenAiTranslator(CONTRACT_MODEL, 1024, 'low', $images),
    ];
}

/**
 * Zavolá model přes skutečný překladač a transport, který přehraje nahraný stream.
 *
 * @return array{reply: Reply, events: list<array<string, string|int>>, transport: RecordedTransport}
 */
function replayed(string $format, string $scenario, ?Prompt $prompt = null): array
{
    $transport = RecordedTransport::fixture($format, $scenario);
    $model = new ProviderModel('Test', translators()[$format](new Images(Storage::disk('images'))), $transport);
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
        ->and($call->input)->toBe(['shrnuti' => 'Kape baterie', 'filtry' => []])
        ->and(Codec::toCanonical($reply))->toContain('"input":{"shrnuti":"Kape baterie","filtry":{}}')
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
            ['type' => 'tool_call_start', 'tool_call_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'index' => 2, 'name' => 'preda_remeslnikovi'],
            ['type' => 'tool_call_delta', 'index' => 2, 'partial_json' => '{"shrnuti": "Kape baterie", '],
            ['type' => 'tool_call_delta', 'index' => 2, 'partial_json' => '"filtry": {}}'],
            ['type' => 'tool_call_end', 'index' => 2],
        ]);
});

it('skládá volání nástrojů podle index, i když id přijde jen v prvním kousku a kousky se střídají', function () {
    ['reply' => $reply, 'events' => $events] = replayed(OpenAiTranslator::FORMAT, 'two-tool-calls');

    expect(array_map(fn (ToolCall $call) => [$call->id, $call->name, $call->inputJson], $reply->toolCalls()))->toBe([
        ['call_A1b2C3d4E5f6G7h8', 'najdi_zakaznika', '{}'],
        ['call_H8g7F6e5D4c3B2a1', 'hledej_cenik', '{"dotaz":"baterie","filtry":{}}'],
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
                new ToolCall('call_1', 'najdi_zakaznika', '{}'),
                new ToolCall('call_2', 'hledej_cenik', '{"dotaz":"baterie","filtry":{}}'),
            ]),
            Message::toolResults(new ToolResult('call_1', 'Zákaznice Jana Nováková.'), new ToolResult('call_2', 'Ceník tuhle položku nemá.', isError: true)),
        ],
        purpose: 'test',
        tools: [new Tool('hledej_cenik', 'Hledá v ceníku.', '{"type":"object","properties":{"dotaz":{"type":"string"},"filtry":{"type":"object","properties":{}}},"required":["dotaz"],"additionalProperties":false}')],
    );

    $sent = replayed($format, 'text', $prompt)['transport']->sent;

    // Bez asociativních polí: `{}` a `[]` se v porovnání liší.
    expect($sent)->toHaveCount(1)
        ->and(json_decode($sent[0]->body))->toEqual(json_decode((string) file_get_contents(base_path("tests/Fixtures/Ai/{$format}/request.json"))));
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT]);

it('neprůhledný blok pošle beze změny i po změně modelu nebo geo profilu, blok jiného formátu vynechá', function (string $format, string $producedBy) {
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
    'jiný model (přechod Sonnet → Haiku)' => 'eu.anthropic.claude-sonnet-5-5',
    'jiný geo profil' => 'global.anthropic.claude-haiku-5-5',
]);

it('obrázek, který neodpovídá otisku, nepošle', function (string $format) {
    $prompt = new Prompt('', [new Message(Role::User, [new Image('image/png', 'zakazky/baterie.png', str_repeat('0', 64))])], 'test');

    expect(fn () => replayed($format, 'text', $prompt))->toThrow(ModelFailed::class, 'neodpovídá otisku');
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT]);
