<?php

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\ChatCompletions\ChatTranslator;
use App\Domain\Ai\Internal\OpenAiResponses\OpenAiTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\Message;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\ToolUse;
use Illuminate\Support\Facades\Storage;

/*
 * Request vynucené odpovědi (#1068, review PR #1076 B1) ve tvaru API každého překladače: rozhovor
 * s voláním nástroje a jeho výsledkem, nástroje zůstanou (bez strict), model je volat nesmí
 * (`tool_choice: none`) a odpoví podle schématu. Fake model tvar requestu neověří, proto kontrakt tady.
 */

const FORCED_SCHEMA = '{"type":"object","properties":{"text":{"type":"string"}},"required":["text"],"additionalProperties":false}';

/** Překladač formátu se skutečným modelem, u kterého zná přemýšlení. */
function forcedTranslator(string $format): Translator
{
    Storage::fake('images');
    $images = new Images(Storage::disk('images'));

    return match ($format) {
        AnthropicTranslator::FORMAT => new AnthropicTranslator('claude-haiku-5-5', 1024, $images),
        OpenAiTranslator::FORMAT => new OpenAiTranslator('gpt-6-luna', 1024, $images),
        ChatTranslator::FORMAT => new ChatTranslator('mistral-small-2603', 1024, $images),
        default => throw new InvalidArgumentException("Neznámý formát {$format}."),
    };
}

/** Rozhovor tahu po čtecím nástroji, se kterým model skončil textem. */
function readToolPrompt(): Prompt
{
    return new Prompt(
        system: 'Jsi Bára.',
        messages: [
            Message::user('Kolik stojí výměna baterie?'),
            new Message(Role::Assistant, [new Text('Podívám se.'), new ToolCall('call_1', 'search_price_list', '{"query":"baterie"}')]),
            Message::toolResults(new ToolResult('call_1', 'Baterie: 500 Kč.')),
        ],
        purpose: Prompt::PURPOSE_TURN,
        tools: [
            new Tool('answer', 'Odpoví.', FORCED_SCHEMA, strict: true),
            new Tool('search_price_list', 'Hledá v ceníku.', '{"type":"object","properties":{"query":{"type":"string"}},"required":["query"],"additionalProperties":false}'),
        ],
        thinking: Thinking::Off,
        parallelToolCalls: false,
    );
}

function forcedBody(string $format, Prompt $prompt): stdClass
{
    return json_decode(forcedTranslator($format)->request($prompt)->body);
}

it('Anthropic: nástroje zůstanou bez strict, tool_choice none, schéma v output_config a historie s tool_use', function () {
    $body = forcedBody(AnthropicTranslator::FORMAT, readToolPrompt()->answering(new OutputSchema('answer', FORCED_SCHEMA)));

    expect(array_column($body->tools, 'name'))->toBe(['answer', 'search_price_list'])
        ->and(array_filter($body->tools, fn (stdClass $tool) => isset($tool->strict)))->toBe([])
        ->and($body->tool_choice)->toEqual((object) ['type' => 'none'])
        ->and($body->output_config->format->type)->toBe('json_schema')
        ->and($body->messages[1]->content[1]->type)->toBe('tool_use')
        ->and($body->messages[2]->content[0]->type)->toBe('tool_result');
});

it('OpenAI Responses: nástroje zůstanou s strict false, tool_choice none a schéma v text.format', function () {
    $body = forcedBody(OpenAiTranslator::FORMAT, readToolPrompt()->answering(new OutputSchema('answer', FORCED_SCHEMA)));

    expect(array_column($body->tools, 'name'))->toBe(['answer', 'search_price_list'])
        ->and(array_column($body->tools, 'strict'))->toBe([false, false])
        ->and($body->tool_choice)->toBe('none')
        ->and($body->text->format->name)->toBe('answer');
});

it('Chat Completions: nástroje zůstanou, tool_choice none a schéma v response_format', function () {
    $body = forcedBody(ChatTranslator::FORMAT, readToolPrompt()->answering(new OutputSchema('answer', FORCED_SCHEMA)));

    expect(array_map(fn (stdClass $tool) => $tool->function->name, $body->tools))->toBe(['answer', 'search_price_list'])
        ->and(array_map(fn (stdClass $tool) => $tool->function->strict, $body->tools))->toBe([false, false])
        ->and($body->tool_choice)->toBe('none')
        ->and($body->response_format->json_schema->name)->toBe('answer');
});

it('běžný request s nástroji tool_choice none nenese', function (string $format) {
    $body = forcedBody($format, readToolPrompt());

    expect($body->tool_choice ?? null)->not->toBe('none')
        ->and($body->tool_choice ?? null)->not->toEqual((object) ['type' => 'none']);
})->with([AnthropicTranslator::FORMAT, OpenAiTranslator::FORMAT, ChatTranslator::FORMAT]);

it('kodek vynucený request uloží a přečte beze změny; záznam bez klíče smí nástroje volat', function () {
    $forced = readToolPrompt()->answering(new OutputSchema('answer', FORCED_SCHEMA));
    $canonical = json_decode(Codec::toCanonical($forced), true);
    unset($canonical['tool_usage']);

    expect(Codec::promptFromCanonical(Codec::toCanonical($forced)))->toEqual($forced)
        ->and($forced->toolUse)->toBe(ToolUse::None)
        ->and(Codec::promptFromCanonical((string) json_encode($canonical))->toolUse)->toBe(ToolUse::Auto);
});
