<?php

namespace App\Domain\Ai\Internal;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\AssistantMessageParam;
use Anthropic\Messages\OutputConfig;
use Anthropic\Messages\OutputConfig\Effort;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\RawContentBlockStartEvent;
use Anthropic\Messages\RawMessageDeltaEvent;
use Anthropic\Messages\RawMessageStartEvent;
use Anthropic\Messages\TextBlockParam;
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
use Exception;
use Generator;
use Illuminate\Support\Facades\Log;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use stdClass;
use Throwable;

/**
 * Claude přes Amazon Bedrock: Messages API na `bedrock-runtime` (`/anthropic/v1/messages`),
 * volané oficiálním Anthropic SDK. Odpověď se vždy streamuje (SSE).
 *
 * Do {@see ModelFailed} balí jen chyby poskytovatele (SDK, síť, stream). SDK události
 * dekóduje do asociativních polí, takže prázdný objekt přímo v začátku bloku (mimo delty)
 * se k adaptéru dostane jako `[]`; vstup skládaný z delt si adaptér dekóduje sám a `{}` drží.
 */
final readonly class BedrockModel implements Model
{
    /** Delty, které se připojí k textovému poli bloku: typ delty => pole. */
    private const array APPENDED = [
        'text_delta' => 'text',
        'thinking_delta' => 'thinking',
        'signature_delta' => 'signature',
    ];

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
        } catch (AnthropicException|ClientExceptionInterface $e) {
            throw self::failed($e);
        }

        return $this->collect(self::read($stream), $onText);
    }

    /**
     * Události streamu. Co vyhodí čtení streamu (SDK, síť, useknutý nebo poškozený stream), je
     * selhání poskytovatele. Výjimka z kódu, který události zpracovává (`$onText` volajícího),
     * sem nepatří a projde beze změny.
     *
     * @param  iterable<mixed>  $events
     * @return Generator<int, mixed>
     */
    private static function read(iterable $events): Generator
    {
        $iterator = (static function () use ($events): Generator {
            yield from $events;
        })();

        while (true) {
            try {
                if (! $iterator->valid()) {
                    return;
                }
                $event = $iterator->current();
            } catch (Exception $e) {
                throw self::failed($e);
            }

            yield $event;

            try {
                $iterator->next();
            } catch (Exception $e) {
                throw self::failed($e);
            }
        }
    }

    /**
     * Poskládá streamované události do celé odpovědi. Každý blok se drží tak, jak přišel,
     * a delty se do něj doplňují; bloky, kterým doména nerozumí, tak jdou zpátky beze změny.
     *
     * @param  iterable<mixed>  $events
     * @param  (Closure(string): void)|null  $onText
     */
    private function collect(iterable $events, ?Closure $onText): Reply
    {
        /** @var array<int, stdClass> $blocks */
        $blocks = [];
        /** @var array<int, string> $inputs vstup bloku poskládaný z `input_json_delta` */
        $inputs = [];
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
                $blocks[$event->index] = self::object($event->contentBlock);
            } elseif ($event instanceof RawContentBlockDeltaEvent) {
                $block = $blocks[$event->index] ?? throw ModelFailed::because("Bedrock: delta pro neznámý blok {$event->index}.");
                $delta = self::object($event->delta);
                $type = self::string($delta, 'type');
                $field = self::APPENDED[$type] ?? null;

                if ($type === 'input_json_delta') {
                    $inputs[$event->index] = ($inputs[$event->index] ?? '').self::string($delta, 'partial_json');
                } elseif ($field !== null) {
                    $piece = self::string($delta, $field);
                    $block->{$field} = self::string($block, $field).$piece;

                    if ($type === 'text_delta' && $onText !== null && $piece !== '' && self::string($block, 'type') === 'text') {
                        $onText($piece);
                    }
                } elseif ($type === 'citations_delta') {
                    $block->citations = [...(is_array($block->citations ?? null) ? $block->citations : []), $delta->citation ?? null];
                } else {
                    Log::warning('Bedrock poslal deltu, kterou adaptér nezná.', ['type' => $type]);
                }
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
        $content = [];
        foreach ($blocks as $index => $block) {
            $finished = $this->finish($block, $inputs[$index] ?? null, $stopReason);

            if ($finished !== null) {
                $content[] = $finished;
            }
        }

        return new Reply($content, self::stopReason($stopReason), new Usage($input, $output, $cacheRead, $cacheWrite));
    }

    /**
     * Hotový blok pro doménu, nebo `null`, když ho nejde vrátit (a v dalším kole poslat zpátky).
     *
     * @param  string|null  $input  vstup z `input_json_delta`, když nějaký přišel
     */
    private function finish(stdClass $block, ?string $input, string $stopReason): Text|ToolCall|OpaqueBlock|null
    {
        // Odpověď useknutá jiným důvodem než voláním nástroje (max_tokens, okno,
        // odmítnutí, neznámý důvod) může mít poslední blok nedokončený.
        $cut = ! in_array($stopReason, ['tool_use', 'end_turn', 'stop_sequence'], true);

        switch (self::string($block, 'type')) {
            case 'text':
                // Prázdný textový blok by API v dalším kole odmítlo.
                $text = self::string($block, 'text');

                return $text === '' ? null : new Text($text);
            case 'tool_use':
                // Nedokončené volání nástroje nevracet; prázdný vstup u useknutí je taky nedokončený.
                if ($stopReason !== 'tool_use' && ! self::isFilledJson($input ?? '')) {
                    return null;
                }

                return new ToolCall(self::string($block, 'id'), self::string($block, 'name'), $this->toolInput($input ?? ''));
            case 'thinking':
                // Přemýšlení bez podpisu by API v dalším kole odmítlo.
                if ($cut && self::string($block, 'signature') === '') {
                    return null;
                }
        }

        // Přemýšlení a bloky, kterým adaptér nerozumí (nový typ, serverový nástroj), nesmí
        // zahodit celou odpověď: vrátí se tak, jak přišly, a v dalším kole se tak i pošlou zpátky.
        if ($input !== null) {
            if ($cut && ! self::isFilledJson($input)) {
                return null;
            }

            $block->input = trim($input) === '' ? new stdClass : self::decode($input, 'vstup bloku');
        }

        try {
            return new OpaqueBlock(json_encode($block, JSON_THROW_ON_ERROR));
        } catch (JsonException $e) {
            throw ModelFailed::because('Bedrock: blok odpovědi nejde uložit.', $e);
        }
    }

    /**
     * Blok nebo delta ve tvaru API, jak přišly. Rozhoduje typ z dat, ne třída: neznámý typ
     * SDK napasuje na nejpodobnější třídu (blok s `id` třeba na ToolUseBlock), data ale
     * nechá beze změny.
     */
    private static function object(mixed $sdk): stdClass
    {
        try {
            $object = self::decode(json_encode($sdk, JSON_THROW_ON_ERROR), 'událost streamu');
        } catch (JsonException $e) {
            throw ModelFailed::because('Bedrock: událost streamu nejde přečíst.', $e);
        }

        return $object instanceof stdClass ? $object : throw ModelFailed::because('Bedrock: událost streamu není objekt.');
    }

    /**
     * JSON s objekty jako objekty: `{}` zůstane `{}`, ne `[]`.
     */
    private static function decode(string $json, string $what): mixed
    {
        try {
            return json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ModelFailed::because("Bedrock: {$what} není platný JSON.", $e);
        }
    }

    private static function string(stdClass $object, string $field): string
    {
        return is_string($object->{$field} ?? null) ? $object->{$field} : '';
    }

    private static function failed(Throwable $e): ModelFailed
    {
        return $e instanceof ModelFailed ? $e : ModelFailed::because('Bedrock: '.$e->getMessage(), $e);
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
        // Blok, kterému doména nerozumí (i přemýšlení), jde zpátky jako surový JSON, jak přišel.
        $content = array_map(fn (Text|ToolCall|ToolResult|OpaqueBlock $block) => match (true) {
            $block instanceof Text => TextBlockParam::with($block->text),
            $block instanceof ToolCall => ToolUseBlockParam::with(id: $block->id, input: $block->input, name: $block->name),
            $block instanceof ToolResult => ToolResultBlockParam::with(toolUseID: $block->toolCallId, content: $block->content, isError: $block->isError),
            default => $block,
        }, $message->content);

        // SDK surový blok pošle beze změny, jeho typy ho ale neznají.
        return $message->role === Role::User
            ? UserMessageParam::with($content) // @phpstan-ignore argument.type
            : AssistantMessageParam::with($content); // @phpstan-ignore argument.type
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
