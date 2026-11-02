<?php

namespace App\Domain\Ai\Internal;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\AssistantMessageParam;
use Anthropic\Messages\InputJSONDelta;
use Anthropic\Messages\OutputConfig;
use Anthropic\Messages\OutputConfig\Effort;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\RawContentBlockStartEvent;
use Anthropic\Messages\RawMessageDeltaEvent;
use Anthropic\Messages\RawMessageStartEvent;
use Anthropic\Messages\RedactedThinkingBlockParam;
use Anthropic\Messages\SignatureDelta;
use Anthropic\Messages\TextBlockParam;
use Anthropic\Messages\TextDelta;
use Anthropic\Messages\ThinkingBlockParam;
use Anthropic\Messages\ThinkingDelta;
use Anthropic\Messages\Tool as SdkTool;
use Anthropic\Messages\Tool\InputSchema;
use Anthropic\Messages\ToolResultBlockParam;
use Anthropic\Messages\ToolUseBlockParam;
use Anthropic\Messages\UserMessageParam;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;
use Closure;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * Claude přes Amazon Bedrock: Messages API na `bedrock-runtime` (`/anthropic/v1/messages`),
 * volané oficiálním Anthropic SDK. Odpověď se vždy streamuje (SSE).
 */
final readonly class BedrockModel implements Model
{
    public function __construct(
        private Client $client,
        private string $model,
        private int $maxTokens,
        private ?Effort $effort,
    ) {}

    public function reply(Prompt $prompt, ?Closure $onText = null): Reply
    {
        try {
            $stream = $this->client->messages->createStream(
                maxTokens: $prompt->maxTokens ?? $this->maxTokens,
                messages: array_map($this->message(...), $prompt->messages),
                model: $this->model,
                outputConfig: $this->effort === null ? null : OutputConfig::with(effort: $this->effort),
                system: $prompt->system === '' ? null : $prompt->system,
                tools: $prompt->tools === [] ? null : array_map($this->tool(...), $prompt->tools),
            );

            return $this->collect($stream, $onText);
        } catch (AnthropicException $e) {
            throw ModelFailed::because('Bedrock: '.$e->getMessage(), $e);
        }
    }

    /**
     * Poskládá streamované události do celé odpovědi.
     *
     * @param  iterable<mixed>  $events
     * @param  (Closure(string): void)|null  $onText
     */
    private function collect(iterable $events, ?Closure $onText): Reply
    {
        /** @var array<int, array{type: string, text?: string, id?: string, name?: string, json?: string, thinking?: string, signature?: string, data?: string, raw?: array<string, mixed>}> $blocks */
        $blocks = [];
        $stopReason = null;
        $input = $output = $cacheRead = $cacheWrite = 0;

        foreach ($events as $event) {
            if ($event instanceof RawMessageStartEvent) {
                $usage = $event->message->usage;
                $input = $usage->inputTokens;
                $output = $usage->outputTokens;
                $cacheRead = $usage->cacheReadInputTokens ?? 0;
                $cacheWrite = $usage->cacheCreationInputTokens ?? 0;
            } elseif ($event instanceof RawContentBlockStartEvent) {
                $blocks[$event->index] = $this->start($event->contentBlock);
            } elseif ($event instanceof RawContentBlockDeltaEvent) {
                $block = $blocks[$event->index] ?? throw ModelFailed::because("Bedrock: delta pro neznámý blok {$event->index}.");
                $delta = $event->delta;

                if ($delta instanceof TextDelta) {
                    $block['text'] = ($block['text'] ?? '').$delta->text;
                    if ($onText !== null && $delta->text !== '') {
                        $onText($delta->text);
                    }
                } elseif ($delta instanceof InputJSONDelta) {
                    $block['json'] = ($block['json'] ?? '').$delta->partialJSON;
                } elseif ($delta instanceof ThinkingDelta) {
                    $block['thinking'] = ($block['thinking'] ?? '').$delta->thinking;
                } elseif ($delta instanceof SignatureDelta) {
                    $block['signature'] = ($block['signature'] ?? '').$delta->signature;
                }

                $blocks[$event->index] = $block;
            } elseif ($event instanceof RawMessageDeltaEvent) {
                $stopReason = $event->delta->stopReason;
                $output = $event->usage->outputTokens;
                $input = $event->usage->inputTokens ?? $input;
                $cacheRead = $event->usage->cacheReadInputTokens ?? $cacheRead;
                $cacheWrite = $event->usage->cacheCreationInputTokens ?? $cacheWrite;
            }
        }

        if ($stopReason === null) {
            throw ModelFailed::because('Bedrock: stream skončil bez důvodu zastavení.');
        }

        ksort($blocks);

        // Odpověď useknutá jiným důvodem než voláním nástroje (max_tokens, okno,
        // odmítnutí, neznámý důvod) může mít poslední blok nedokončený.
        $cut = ! in_array($stopReason, ['tool_use', 'end_turn', 'stop_sequence'], true);

        $blocks = array_filter($blocks, fn (array $block) => match ($block['type']) {
            // Prázdný textový blok by API v dalším kole odmítlo.
            'text' => ($block['text'] ?? '') !== '',
            // Nedokončené volání nástroje nevracet; prázdný vstup u useknutí je taky nedokončený.
            'tool_use' => $stopReason === 'tool_use' || self::isFilledJson($block['json'] ?? ''),
            // Přemýšlení bez podpisu by API v dalším kole odmítlo.
            'thinking' => ! $cut || ($block['signature'] ?? '') !== '',
            default => true,
        });

        return new Reply(
            array_values(array_map($this->finish(...), $blocks)),
            self::stopReason($stopReason),
            new Usage($input, $output, $cacheRead, $cacheWrite),
        );
    }

    /**
     * @return array{type: string, text?: string, id?: string, name?: string, json?: string, thinking?: string, signature?: string, data?: string, raw?: array<string, mixed>}
     */
    private function start(mixed $block): array
    {
        // Rozhoduje typ z dat, ne třída: neznámý typ SDK napasuje na nejpodobnější třídu
        // (blok s `id` třeba na ToolUseBlock), data ale nechá beze změny.
        $raw = self::raw($block);
        $field = fn (string $key): string => is_string($raw[$key] ?? null) ? $raw[$key] : '';

        return match ($raw['type'] ?? null) {
            'text' => ['type' => 'text', 'text' => $field('text')],
            'tool_use' => ['type' => 'tool_use', 'id' => $field('id'), 'name' => $field('name'), 'json' => ''],
            'thinking' => ['type' => 'thinking', 'thinking' => $field('thinking'), 'signature' => $field('signature')],
            'redacted_thinking' => ['type' => 'redacted_thinking', 'data' => $field('data')],
            // Blok, kterému adaptér nerozumí (nový typ, serverový nástroj), nesmí zahodit
            // celou odpověď: vrátí se beze změny a v dalším kole se tak i pošle zpátky.
            default => ['type' => 'opaque', 'raw' => $raw],
        };
    }

    /**
     * Blok ve tvaru API, jak přišel (SDK model i neznámý typ, který SDK nechá jako pole).
     *
     * @return array<string, mixed>
     */
    private static function raw(mixed $block): array
    {
        try {
            $raw = json_decode(json_encode($block, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ModelFailed::because('Bedrock: blok odpovědi nejde uložit.', $e);
        }

        /** @var array<string, mixed> */
        return is_array($raw) ? $raw : ['type' => 'unknown', 'value' => $raw];
    }

    /**
     * @param  array{type: string, text?: string, id?: string, name?: string, json?: string, thinking?: string, signature?: string, data?: string, raw?: array<string, mixed>}  $block
     */
    private function finish(array $block): Text|ToolCall|OpaqueBlock
    {
        return match ($block['type']) {
            'text' => new Text($block['text'] ?? ''),
            'tool_use' => new ToolCall($block['id'] ?? '', $block['name'] ?? '', $this->toolInput($block['json'] ?? '')),
            'thinking' => new OpaqueBlock(['type' => 'thinking', 'thinking' => $block['thinking'] ?? '', 'signature' => $block['signature'] ?? '']),
            'redacted_thinking' => new OpaqueBlock(['type' => 'redacted_thinking', 'data' => $block['data'] ?? '']),
            default => new OpaqueBlock($block['raw'] ?? []),
        };
    }

    private static function stopReason(string $value): StopReason
    {
        // Nový důvod od poskytovatele nesmí zahodit odpověď, která přišla celá.
        $reason = StopReason::tryFrom($value);

        if ($reason === null) {
            Log::warning('Bedrock vrátil neznámý důvod zastavení.', ['stop_reason' => $value]);
        }

        return $reason ?? StopReason::Unknown;
    }

    private static function isFilledJson(string $json): bool
    {
        return trim($json) !== '' && json_validate($json);
    }

    /**
     * @return array<string, mixed>
     */
    private function toolInput(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }

        try {
            $input = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ModelFailed::because('Bedrock: vstup nástroje není platný JSON.', $e);
        }

        if (! is_array($input) || array_is_list($input) && $input !== []) {
            throw ModelFailed::because('Bedrock: vstup nástroje není objekt.');
        }

        /** @var array<string, mixed> $input */
        return $input;
    }

    private function message(Message $message): UserMessageParam|AssistantMessageParam
    {
        $content = array_map(fn (Text|ToolCall|ToolResult|OpaqueBlock $block) => match (true) {
            $block instanceof Text => TextBlockParam::with($block->text),
            $block instanceof ToolCall => ToolUseBlockParam::with(id: $block->id, input: $block->input, name: $block->name),
            $block instanceof ToolResult => ToolResultBlockParam::with(toolUseID: $block->toolCallId, content: $block->content, isError: $block->isError),
            default => $this->opaque($block),
        }, $message->content);

        // Neznámý blok jde jako pole ve tvaru API; SDK ho pošle beze změny, jeho typy ho ale neznají.
        return $message->role === Role::User
            ? UserMessageParam::with($content) // @phpstan-ignore argument.type
            : AssistantMessageParam::with($content); // @phpstan-ignore argument.type
    }

    /**
     * @return ThinkingBlockParam|RedactedThinkingBlockParam|array<string, mixed>
     */
    private function opaque(OpaqueBlock $block): ThinkingBlockParam|RedactedThinkingBlockParam|array
    {
        $data = $block->block;

        return match ($data['type'] ?? null) {
            'thinking' => ThinkingBlockParam::with(
                signature: is_string($data['signature'] ?? null) ? $data['signature'] : '',
                thinking: is_string($data['thinking'] ?? null) ? $data['thinking'] : '',
            ),
            'redacted_thinking' => RedactedThinkingBlockParam::with(is_string($data['data'] ?? null) ? $data['data'] : ''),
            // Neznámý blok jde zpátky přesně tak, jak přišel.
            default => $data,
        };
    }

    private function tool(Tool $tool): SdkTool
    {
        $schema = $tool->inputSchema;
        /** @var array<string, mixed>|null $properties */
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : null;
        /** @var list<string>|null $required */
        $required = is_array($schema['required'] ?? null) ? array_values($schema['required']) : null;

        $inputSchema = InputSchema::with(properties: $properties, required: $required);

        // Zbytek schématu (např. additionalProperties) SDK pošle beze změny, jeho typ ho ale nezná.
        foreach (array_diff_key($schema, array_flip(['type', 'properties', 'required'])) as $key => $value) {
            $inputSchema[$key] = $value; // @phpstan-ignore offsetAssign.dimType
        }

        return SdkTool::with(inputSchema: $inputSchema, name: $tool->name, description: $tool->description);
    }
}
