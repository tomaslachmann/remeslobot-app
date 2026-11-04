<?php

namespace App\Domain\Ai\Internal\ChatCompletions;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Provider\Decoder;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Provider\ReplyAssembler;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;

/** Chat Completions pro Mistral; serverové nástroje a providerové tvary zůstávají zde. */
final readonly class ChatTranslator implements Translator
{
    public const string FORMAT = 'chat-completions';

    public function __construct(private string $model, private int $maxTokens, private Images $images) {}

    public function request(Prompt $prompt): ProviderRequest
    {
        $reasoning = self::reasoning($this->model, $prompt->thinking, $prompt->effort);
        $system = array_map(fn ($part) => $part->text, $prompt->stablePrefix);
        if ($prompt->system !== '') {
            $system[] = $prompt->system;
        }
        $messages = (new ChatMessages($this->images))->convert($prompt->messages);
        if ($system !== []) {
            array_unshift($messages, ['role' => 'system', 'content' => implode("\n\n", $system)]);
        }
        $body = [
            'model' => $this->model,
            'messages' => $messages,
            'max_tokens' => $prompt->maxTokens ?? $this->maxTokens,
            'stream' => true,
            'parallel_tool_calls' => $prompt->parallelToolCalls,
        ];
        if ($prompt->tools !== []) {
            $body['tools'] = array_map(fn (Tool $tool) => ['type' => 'function', 'function' => [
                'name' => $tool->name, 'description' => $tool->description,
                'parameters' => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'), 'strict' => $tool->strict,
            ]], $prompt->tools);
        }
        if ($prompt->outputSchema !== null) {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => [
                'name' => $prompt->outputSchema->name,
                'schema' => JsonObject::decode($prompt->outputSchema->schema, 'Schéma odpovědi'), 'strict' => true,
            ]];
        }
        if ($reasoning !== null) {
            $body['reasoning_effort'] = $reasoning;
        }

        return new ProviderRequest('v1/chat/completions', [], JsonObject::encode($body));
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort): void
    {
        self::reasoning($this->model, $thinking, $effort);
    }

    public static function reasoning(string $model, Thinking $thinking, ?Effort $effort): ?string
    {
        $small = str_contains($model, 'mistral-small-2603') || str_contains($model, 'mistral-small-4');
        if ($thinking !== Thinking::Adaptive) {
            if (! $small || ($effort !== null && $effort !== Effort::Low)) {
                throw ModelFailed::because("Model `{$model}` neumí přemýšlení `{$thinking->value}` s tímto úsilím.");
            }

            return 'none';
        }

        return $effort?->value;
    }

    public function decoder(ReplyAssembler $reply, Prompt $prompt): Decoder
    {
        return new ChatDecoder($reply, $this->model);
    }
}
