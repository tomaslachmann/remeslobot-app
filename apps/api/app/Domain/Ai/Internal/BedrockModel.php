<?php

namespace App\Domain\Ai\Internal;

use Anthropic\Client;
use Anthropic\Messages\AssistantMessageParam;
use Anthropic\Messages\OutputConfig;
use Anthropic\Messages\OutputConfig\Effort;
use Anthropic\Messages\TextBlockParam;
use Anthropic\Messages\ToolResultBlockParam;
use Anthropic\Messages\UserMessageParam;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use Closure;
use Generator;
use Throwable;

/**
 * Claude přes Amazon Bedrock: Messages API na `bedrock-runtime` (`/anthropic/v1/messages`),
 * volané oficiálním Anthropic SDK. Odpověď se vždy streamuje (SSE) a skládá ji {@see BedrockStream}.
 *
 * Do {@see ModelFailed} balí všechno, co vyhodí SDK, síť, stream nebo zpracování jeho událostí,
 * i nečekanou chybu (`TypeError` z události v nečekaném tvaru). Výjimka z `$onText` volajícího
 * vzniká mimo ně a projde beze změny.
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
            $events = $this->client->messages->createStream(
                maxTokens: $prompt->maxTokens ?? $this->maxTokens,
                messages: array_map($this->message(...), $prompt->messages),
                model: $this->model,
                outputConfig: $this->effort === null ? null : OutputConfig::with(effort: $this->effort),
                system: $prompt->system === '' ? null : $prompt->system,
                // Nástroj jde jako surový JSON (`Tool::jsonSerialize`), SDK ho pošle beze změny.
                tools: $prompt->tools === [] ? null : $prompt->tools, // @phpstan-ignore argument.type
            );
        } catch (Throwable $e) {
            throw self::failed($e);
        }

        $stream = new BedrockStream;

        foreach (self::read($events) as $event) {
            try {
                $text = $stream->add($event);
            } catch (Throwable $e) {
                throw self::failed($e);
            }

            if ($text !== null && $onText !== null) {
                $onText($text);
            }
        }

        try {
            return $stream->reply();
        } catch (Throwable $e) {
            throw self::failed($e);
        }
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
            } catch (Throwable $e) {
                throw self::failed($e);
            }

            yield $event;

            try {
                $iterator->next();
            } catch (Throwable $e) {
                throw self::failed($e);
            }
        }
    }

    private static function failed(Throwable $e): ModelFailed
    {
        return $e instanceof ModelFailed ? $e : ModelFailed::because('Bedrock: '.$e->getMessage(), $e);
    }

    private function message(Message $message): UserMessageParam|AssistantMessageParam
    {
        // Volání nástroje a blok, kterému doména nerozumí (i přemýšlení), jdou zpátky jako surový
        // JSON, jak přišly (`jsonSerialize`): `{}` ve vstupu zůstane objektem.
        $content = array_map(fn (Text|ToolCall|ToolResult|OpaqueBlock $block) => match (true) {
            $block instanceof Text => TextBlockParam::with($block->text),
            $block instanceof ToolResult => ToolResultBlockParam::with(toolUseID: $block->toolCallId, content: $block->content, isError: $block->isError),
            default => $block,
        }, $message->content);

        // SDK surový blok pošle beze změny, jeho typy ho ale neznají.
        return $message->role === Role::User
            ? UserMessageParam::with($content) // @phpstan-ignore argument.type
            : AssistantMessageParam::with($content); // @phpstan-ignore argument.type
    }
}
