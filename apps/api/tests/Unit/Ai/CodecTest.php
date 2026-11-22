<?php

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Image;
use App\Domain\Ai\Message;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;

/*
 * Kanonický formát portu: jeden kodek pro záznam volání, obnovu tahu i eval export.
 */

function canonicalPrompt(): Prompt
{
    return new Prompt(
        system: 'Jsi Bára, AI asistentka.',
        messages: [
            new Message(Role::User, [new Text('Co stojí tahle baterie?'), new Image('image/jpeg', 'zakazky/baterie.jpg', str_repeat('ab', 32))]),
            Message::assistant(canonicalReply()),
            Message::toolResults(new ToolResult('call_1', 'Hledání nic nenašlo.'), new ToolResult('call_2', 'Nástroj nejde použít.', isError: true)),
        ],
        purpose: Prompt::PURPOSE_TURN,
        tools: [new Tool('search', 'Hledá v ceníku.', '{"type":"object","properties":{"filters":{"type":"object","properties":{}}},"required":[]}')],
        maxTokens: 512,
        stablePrefix: [PrefixSegment::short('Jsi Bára, AI asistentka.'), PrefixSegment::long('Firma: Hájek instalace.')],
        mode: 'customer',
    );
}

function canonicalReply(): Reply
{
    return new Reply(
        [
            new OpaqueBlock('{"type":"thinking","thinking":"","signature":"sig","extra":{}}', 'anthropic-messages', 'claude-haiku-5-5'),
            new Text('Podívám se.'),
            new ToolCall('call_1', 'search', '{}'),
            new ToolCall('call_2', 'search', '{"filters":{},"items":[],"count":1.0}'),
        ],
        StopReason::ToolCall,
        new Usage(1200, 85, 800, 10, 20),
    );
}

it('projde tam a zpět beze změny, včetně {} ve vstupu volání a neprůhledného bloku', function () {
    $prompt = canonicalPrompt();
    $reply = canonicalReply();

    expect(Codec::promptFromCanonical(Codec::toCanonical($prompt)))->toEqual($prompt)
        ->and(Codec::replyFromCanonical(Codec::toCanonical($reply)))->toEqual($reply)
        ->and(Codec::toCanonical(Codec::promptFromCanonical(Codec::toCanonical($prompt))))->toBe(Codec::toCanonical($prompt));
});

it('drží surový JSON: {} zůstane objektem, [] polem', function () {
    $response = Codec::toCanonical(canonicalReply());

    expect($response)->toContain('"input":{}')
        ->and($response)->toContain('"input":{"filters":{},"items":[],"count":1.0}')
        ->and($response)->toContain('"data":{"type":"thinking","thinking":"","signature":"sig","extra":{}}')
        ->and(Codec::toCanonical(canonicalPrompt()))->toContain('"parameters_schema":{"type":"object","properties":{"filters":{"type":"object","properties":{}}},"required":[]}');
});

it('má vlastní tvar s verzí: druhy bloků, parameters_schema, doménový důvod zastavení', function () {
    $request = json_decode(Codec::toCanonical(canonicalPrompt()), true);
    $response = json_decode(Codec::toCanonical(canonicalReply()), true);

    expect($request['format_version'])->toBe(Codec::FORMAT_VERSION)
        ->and($response['format_version'])->toBe(Codec::FORMAT_VERSION)
        ->and(array_column($request['messages'][0]['content'], 'kind'))->toBe(['text', 'image'])
        ->and(array_column($request['messages'][2]['content'], 'kind'))->toBe(['tool_result', 'tool_result'])
        ->and($request['messages'][2]['content'][1])->toBe(['kind' => 'tool_result', 'tool_call_id' => 'call_2', 'content' => 'Nástroj nejde použít.', 'is_error' => true])
        ->and(array_column($response['content'], 'kind'))->toBe(['opaque', 'text', 'tool_call', 'tool_call'])
        ->and($response['content'][0])->toMatchArray(['format' => 'anthropic-messages', 'model' => 'claude-haiku-5-5'])
        ->and(array_keys($request['tools'][0]))->toBe(['name', 'description', 'parameters_schema', 'strict'])
        ->and($request)->toMatchArray(['mode' => 'customer', 'output_schema' => null, 'effort' => null, 'thinking' => 'adaptive', 'parallel_calls' => true])
        ->and($request['stable_prefix'])->toBe([
            ['text' => 'Jsi Bára, AI asistentka.', 'lifetime' => 'short'],
            ['text' => 'Firma: Hájek instalace.', 'lifetime' => 'long'],
        ])
        ->and($response['usage'])->toBe([
            'input_tokens' => 1200,
            'output_tokens' => 85,
            'cache_read_tokens' => 800,
            'cache_write_short_tokens' => 10,
            'cache_write_long_tokens' => 20,
        ])
        ->and($response['stop_reason'])->toBe('tool_call');
});

it('obrázek uloží jen jako typ, odkaz a otisk, bez obsahu', function () {
    $request = json_decode(Codec::toCanonical(canonicalPrompt()), true);

    expect($request['messages'][0]['content'][1])->toBe([
        'kind' => 'image',
        'media_type' => 'image/jpeg',
        'ref' => 'zakazky/baterie.jpg',
        'sha256' => str_repeat('ab', 32),
    ]);
});

it('uložený účel tahu z doby před přejmenováním přečte jako současný, ostatní účely nemění (#758)', function (string $stored, string $purpose) {
    $request = json_decode(Codec::toCanonical(canonicalPrompt()));
    $request->purpose = $stored;

    expect(Codec::promptFromCanonical((string) json_encode($request))->purpose)->toBe($purpose);
})->with([
    'starý účel tahu' => ['tah', Prompt::PURPOSE_TURN],
    'současný účel tahu' => [Prompt::PURPOSE_TURN, Prompt::PURPOSE_TURN],
    'eval' => [Prompt::PURPOSE_EVAL, Prompt::PURPOSE_EVAL],
    'jiný účel' => ['change_sentence', 'change_sentence'],
]);

it('záznam bez režimu (před #1135) přečte s režimem null, verze se nemění; obnovený tah režim zachová', function () {
    $request = json_decode(Codec::toCanonical(canonicalPrompt()));
    unset($request->mode);
    $resumed = Codec::promptFromCanonical(Codec::toCanonical(canonicalPrompt()))->followedBy(Message::user('Ještě něco.'));

    expect(Codec::promptFromCanonical((string) json_encode($request))->mode)->toBeNull()
        ->and($resumed->mode)->toBe('customer')
        ->and($resumed->answering(new OutputSchema('odpoved', '{"type":"object"}'))->mode)->toBe('customer');
});

it('záznam jiné verze formátu nepřečte', function (string $json) {
    expect(fn () => Codec::promptFromCanonical($json))->toThrow(UnsupportedFormatVersion::class)
        ->and(fn () => Codec::replyFromCanonical($json))->toThrow(UnsupportedFormatVersion::class);
})->with([
    'starší verze (před poli Promptu z #103)' => '{"format_version":1,"system":"","messages":[],"tools":[],"purpose":"tah","max_tokens":null,"content":[]}',
    'starší verze (před životností segmentu z #135)' => '{"format_version":2,"system":"","messages":[],"tools":[],"purpose":"tah","stable_prefix":["Jsi Bára."],"content":[]}',
    'novější verze' => '{"format_version":5,"system":"","messages":[],"tools":[],"purpose":"tah","content":[]}',
    'bez verze (tvar Messages API)' => '{"system":"","messages":[{"role":"user","content":[{"type":"text","text":"Ahoj"}]}],"tools":[]}',
]);

/**
 * Kanonický záznam verze 3 (#135): stejný jako současný, jen zápis do cache pojmenovaný podle providera.
 *
 * @param  array<string, int>|null  $usage
 */
function storedV3(string $json, ?array $usage = null): string
{
    $record = json_decode($json);
    $record->format_version = 3;
    if ($usage !== null) {
        $record->usage = $usage;
    }

    return (string) json_encode($record, JSON_PRESERVE_ZERO_FRACTION);
}

it('přečte uloženou odpověď verze 3 se zápisem do cache podle providera jako krátkou a dlouhou cache (#754)', function () {
    $stored = storedV3(Codec::toCanonical(canonicalReply()), [
        'input_tokens' => 1200, 'output_tokens' => 85, 'cache_read_tokens' => 800,
        'cache_write_5m_tokens' => 10, 'cache_write_1h_tokens' => 20,
    ]);

    expect(Codec::replyFromCanonical($stored))->toEqual(canonicalReply())
        ->and(Codec::replyFromCanonical($stored)->usage)->toEqual(new Usage(1200, 85, 800, cacheWriteShortTokens: 10, cacheWriteLongTokens: 20));
});

it('obnoví tah z requestu i odpovědi verze 3 a dál zapisuje už současnou verzi', function () {
    $prompt = Codec::promptFromCanonical(storedV3(Codec::toCanonical(canonicalPrompt())));
    $reply = Codec::replyFromCanonical(storedV3(Codec::toCanonical(canonicalReply()), [
        'input_tokens' => 1200, 'output_tokens' => 85, 'cache_read_tokens' => 800,
        'cache_write_5m_tokens' => 10, 'cache_write_1h_tokens' => 20,
    ]));

    expect($prompt)->toEqual(canonicalPrompt())
        ->and(json_decode(Codec::toCanonical($prompt), true)['format_version'])->toBe(Codec::FORMAT_VERSION)
        ->and(json_decode(Codec::toCanonical($reply), true)['usage'])->toHaveKeys(['cache_write_short_tokens', 'cache_write_long_tokens'])
        ->and(Codec::readableVersions())->toBe([3, 4])
        ->and(max(Codec::readableVersions()))->toBe(Codec::FORMAT_VERSION);
});

it('odpověď bez kolonek zápisu do cache své verze odmítne: verze 4 se jmény verze 3 ani naopak', function (int $version, string $short, string $long) {
    $usage = ['input_tokens' => 1, 'output_tokens' => 1, 'cache_read_tokens' => 0, $short => 0, $long => 0];
    $json = json_encode(['format_version' => $version, 'content' => [], 'stop_reason' => 'end_turn', 'usage' => $usage]);

    expect(fn () => Codec::replyFromCanonical((string) $json))->toThrow(InvalidArgumentException::class);
})->with([
    'verze 4 se jmény verze 3' => [4, 'cache_write_5m_tokens', 'cache_write_1h_tokens'],
    'verze 3 se jmény verze 4' => [3, 'cache_write_short_tokens', 'cache_write_long_tokens'],
]);

it('request s neznámou hodnotou pole Promptu odmítne', function (string $field, mixed $value) {
    $request = json_decode(Codec::toCanonical(canonicalPrompt()), true);
    $request[$field] = $value;

    expect(fn () => Codec::promptFromCanonical((string) json_encode($request)))->toThrow(InvalidArgumentException::class);
})->with([
    'úsilí' => ['effort', 'nejvic'],
    'přemýšlení' => ['thinking', 'trochu'],
    'paralelní volání' => ['parallel_calls', 'ano'],
    'stabilní prefix' => ['stable_prefix', 'Jsi Bára.'],
    'segment prefixu jako řetězec' => ['stable_prefix', ['Jsi Bára.']],
    'prázdný segment prefixu' => ['stable_prefix', [['text' => '', 'lifetime' => 'short']]],
    'segment prefixu jen z bílých znaků' => ['stable_prefix', [['text' => " \n\t", 'lifetime' => 'short']]],
    'segment prefixu bez životnosti' => ['stable_prefix', [['text' => 'Jsi Bára.']]],
    'neznámá životnost segmentu' => ['stable_prefix', [['text' => 'Jsi Bára.', 'lifetime' => 'věčná']]],
    'segment prefixu bez textu' => ['stable_prefix', [['lifetime' => 'short']]],
    'schéma odpovědi bez jména' => ['output_schema', ['schema' => ['type' => 'object']]],
]);

it('blok neznámého druhu nebo v nečekaném tvaru odmítne', function (string $block) {
    expect(fn () => Codec::replyFromCanonical('{"format_version":'.Codec::FORMAT_VERSION.',"content":['.$block.'],"stop_reason":"end_turn","usage":{"input_tokens":0,"output_tokens":0,"cache_read_tokens":0,"cache_write_short_tokens":0,"cache_write_long_tokens":0}}'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'neznámý druh' => '{"kind":"video","ref":"x"}',
    'vstup volání jako pole' => '{"kind":"tool_call","id":"call_1","name":"search","input":[]}',
    'výsledek nástroje v odpovědi' => '{"kind":"tool_result","tool_call_id":"call_1","content":"x","is_error":false}',
]);

it('odmítne surový JSON, který není objekt', function (Closure $create) {
    expect(fn () => $create('[]'))->toThrow(InvalidArgumentException::class, 'musí být JSON objekt')
        ->and(fn () => $create('{'))->toThrow(InvalidArgumentException::class, 'není platný JSON');
})->with([
    'blok odpovědi' => fn (string $json) => new OpaqueBlock($json, 'anthropic-messages', 'model'),
    'schéma parametrů' => fn (string $json) => new Tool('search', 'Hledá.', $json),
    'vstup nástroje' => fn (string $json) => new ToolCall('call_1', 'search', $json),
]);
