<?php

namespace App\Domain\Ai\Internal\ChatCompletions;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Provider\Decoder;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\Instructions;
use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Provider\ReplyAssembler;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolUse;

/** Chat Completions pro Mistral; serverové nástroje a providerové tvary zůstávají zde. */
final readonly class ChatTranslator implements Translator
{
    public const string FORMAT = 'chat-completions';

    public function __construct(private string $model, private int $maxTokens, private Images $images) {}

    public function request(Prompt $prompt): ProviderRequest
    {
        $reasoning = ReasoningModes::param($this->model, $prompt->thinking, $prompt->effort);
        $system = Instructions::of($prompt);
        $messages = (new ChatMessages($this->images))->convert($prompt->messages);
        if ($system !== '') {
            array_unshift($messages, ['role' => 'system', 'content' => $system]);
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
            // Nástroje bez volání zůstanou v requestu kvůli historii a cache.
            if ($prompt->toolUse === ToolUse::None) {
                $body['tool_choice'] = 'none';
            }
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
        ReasoningModes::param($this->model, $thinking, $effort);
    }

    public function decoder(ReplyAssembler $reply, Prompt $prompt): Decoder
    {
        return new ChatDecoder($reply, $this->model);
    }
}
