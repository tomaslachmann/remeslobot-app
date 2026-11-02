<?php

namespace App\Domain\Ai\Internal\AnthropicMessages;

use App\Domain\Ai\Block;
use App\Domain\Ai\Image;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Provider\Decoder;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Provider\ReplyAssembler;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;

/**
 * Překladač Anthropic Messages API (Claude přímo i přes Bedrock). Odpověď se vždy streamuje
 * (SSE), čte ji {@see AnthropicDecoder}.
 */
final readonly class AnthropicTranslator implements Translator
{
    public const string FORMAT = 'anthropic-messages';

    /** Verze API, kterou posílalo i dřívější SDK. */
    private const string VERSION = '2026-10-21';

    private const array EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /**
     * @param  string|null  $effort  úsilí modelu; `null` = výchozí hodnota modelu
     *
     * @throws ModelFailed když úsilí model nezná
     */
    public function __construct(
        private string $model,
        private int $maxTokens,
        private ?string $effort,
        private Images $images,
    ) {
        if ($effort !== null && ! in_array($effort, self::EFFORTS, true)) {
            throw ModelFailed::because("Neznámé úsilí modelu `{$effort}` (AI_EFFORT).");
        }
    }

    public function request(Prompt $prompt): ProviderRequest
    {
        $body = array_filter([
            'model' => $this->model,
            'max_tokens' => $prompt->maxTokens ?? $this->maxTokens,
            'stream' => true,
            'system' => $prompt->system === '' ? null : $prompt->system,
            'messages' => array_values(array_filter(array_map($this->message(...), $prompt->messages))),
            'tools' => $prompt->tools === [] ? null : array_map(fn (Tool $tool) => [
                'name' => $tool->name,
                'description' => $tool->description,
                'input_schema' => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'),
            ], $prompt->tools),
            'output_config' => $this->effort === null ? null : ['effort' => $this->effort],
        ], fn (mixed $value) => $value !== null);

        return new ProviderRequest('v1/messages', ['anthropic-version' => self::VERSION], JsonObject::encode($body));
    }

    public function decoder(ReplyAssembler $reply): Decoder
    {
        return new AnthropicDecoder($reply, $this->model);
    }

    /**
     * Zpráva ve tvaru API, nebo `null`, když v ní po vynechání cizích bloků nic nezbylo.
     *
     * @return array{role: string, content: list<mixed>}|null
     */
    private function message(Message $message): ?array
    {
        $content = array_values(array_filter(
            array_map($this->block(...), $message->content),
            fn (mixed $block) => $block !== null,
        ));

        return $content === [] ? null : ['role' => $message->role->value, 'content' => $content];
    }

    private function block(Block $block): mixed
    {
        return match (true) {
            $block instanceof Text => ['type' => 'text', 'text' => $block->text],
            $block instanceof ToolCall => ['type' => 'tool_use', 'id' => $block->id, 'name' => $block->name, 'input' => JsonObject::decode($block->inputJson, 'Vstup nástroje')],
            $block instanceof ToolResult => ['type' => 'tool_result', 'tool_use_id' => $block->toolCallId, 'content' => $block->content, 'is_error' => $block->isError],
            $block instanceof Image => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $block->mediaType, 'data' => $this->images->base64($block)]],
            // Blok jiného formátu nebo modelu by poskytovatel odmítl (i při přechodu Sonnet → Haiku).
            $block instanceof OpaqueBlock => $block->belongsTo(self::FORMAT, $this->model) ? JsonObject::decode($block->json, 'Blok odpovědi') : null,
            default => throw ModelFailed::because(sprintf('Blok `%s` překladač neumí.', $block::kind())),
        };
    }
}
