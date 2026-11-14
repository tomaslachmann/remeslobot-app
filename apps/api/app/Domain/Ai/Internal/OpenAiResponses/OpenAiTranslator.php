<?php

namespace App\Domain\Ai\Internal\OpenAiResponses;

use App\Domain\Ai\Block;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Image;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Provider\Decoder;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\Instructions;
use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Provider\ReplyAssembler;
use App\Domain\Ai\Internal\Provider\ToolOutput;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\ToolUse;

/**
 * Překladač OpenAI Responses API (Azure OpenAI; Responses kvůli zpětnému posílání reasoning
 * položek). Rozhovor jde jako seznam položek: zpráva, volání funkce, výstup funkce, reasoning.
 * Bez uložení u poskytovatele (`store: false`), reasoning se proto posílá zašifrovaný zpátky.
 * Odpověď se streamuje (SSE), čte ji {@see OpenAiDecoder}.
 *
 * Pole `Promptu`: strict nástroj → `strict` (a vypnutá paralelní volání), schéma odpovědi →
 * `text.format`, přemýšlení a úsilí → `reasoning` ({@see ReasoningModes}), bez paralelních
 * volání → `parallel_tool_calls`, nástroje bez volání → `tool_choice: none`, stabilní prefix →
 * `prompt_cache_key`.
 */
final readonly class OpenAiTranslator implements Translator
{
    public const string FORMAT = 'openai-responses';

    public function __construct(
        private string $model,
        private int $maxTokens,
        private Images $images,
        private ?string $deployment = null,
    ) {}

    /**
     * @throws ModelFailed když model nastavené přemýšlení neumí (před odesláním requestu)
     */
    public function request(Prompt $prompt): ProviderRequest
    {
        $reasoning = ReasoningModes::param($this->model, $prompt->thinking, $prompt->effort);
        $instructions = Instructions::of($prompt);
        $body = array_filter([
            'model' => $this->deployment ?? $this->model,
            'instructions' => $instructions === '' ? null : $instructions,
            'input' => $this->items($prompt->messages),
            'tools' => $prompt->tools === [] ? null : array_map(self::tool(...), $prompt->tools),
            // Strict nástroj chce vypnutá paralelní volání (návrh §1.7).
            'parallel_tool_calls' => $prompt->tools === [] ? null : $prompt->parallelToolCalls && Tool::onlyStrict($prompt->tools) === [],
            // Nástroje bez volání zůstanou v requestu kvůli historii a cache.
            'tool_choice' => $prompt->tools !== [] && $prompt->toolUse === ToolUse::None ? 'none' : null,
            'text' => $prompt->outputSchema === null ? null : ['format' => [
                'type' => 'json_schema',
                'name' => $prompt->outputSchema->name,
                'schema' => JsonObject::decode($prompt->outputSchema->schema, 'Schéma odpovědi'),
                'strict' => true,
            ]],
            'max_output_tokens' => $prompt->maxTokens ?? $this->maxTokens,
            'reasoning' => $reasoning,
            'prompt_cache_key' => self::cacheKey($prompt),
            'include' => ['reasoning.encrypted_content'],
            'store' => false,
            'stream' => true,
        ], fn (mixed $value) => $value !== null);

        return new ProviderRequest('responses', [], JsonObject::encode($body));
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort): void
    {
        ReasoningModes::param($this->model, $thinking, $effort);
    }

    public function decoder(ReplyAssembler $reply, Prompt $prompt): Decoder
    {
        return new OpenAiDecoder($reply, $this->model);
    }

    /**
     * @return array<string, mixed>
     */
    private static function tool(Tool $tool): array
    {
        return [
            'type' => 'function',
            'name' => $tool->name,
            'description' => $tool->description,
            'parameters' => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'),
            // Výslovně i `false`: bez něj Responses schéma podle možnosti samo převede na strict.
            'strict' => $tool->strict,
        ];
    }

    /**
     * Klíč cache pro stabilní prefix: requesty se stejnými nástroji a prefixem jdou na stejnou
     * cache. OpenAI cachuje prefix sám, klíč jen směruje; bez stabilního prefixu se neposílá.
     * Dlouhou retenci (`prompt_cache_retention`) zatím nemapujeme, životnost segmentu do klíče
     * proto nepatří.
     */
    private static function cacheKey(Prompt $prompt): ?string
    {
        if ($prompt->stablePrefix === []) {
            return null;
        }

        $tools = array_map(fn (Tool $tool) => [$tool->name, $tool->description, $tool->parametersSchema, $tool->strict], $prompt->tools);

        return substr(hash('sha256', JsonObject::encode([$tools, self::prefixTexts($prompt)])), 0, 32);
    }

    /**
     * @return list<string>
     */
    private static function prefixTexts(Prompt $prompt): array
    {
        return array_map(fn (PrefixSegment $segment) => $segment->text, $prompt->stablePrefix);
    }

    /**
     * Položky vstupu. Text a obrázky jedné zprávy jdou jako jedna položka `message`; volání,
     * výsledky a neprůhledné bloky jako samostatné položky v pořadí, v jakém jsou v rozhovoru.
     *
     * @param  list<Message>  $messages
     * @return list<mixed>
     */
    private function items(array $messages): array
    {
        $items = [];

        foreach ($messages as $message) {
            $parts = [];

            foreach ($message->content as $block) {
                $part = $this->part($message->role, $block);

                if ($part !== null) {
                    $parts[] = $part;

                    continue;
                }

                $items = [...$items, ...self::message($message->role, $parts)];
                $parts = [];
                $item = $this->item($block);

                if ($item !== null) {
                    $items[] = $item;
                }
            }

            $items = [...$items, ...self::message($message->role, $parts)];
        }

        return $items;
    }

    /**
     * Část obsahu zprávy (text, obrázek), nebo `null`, když blok jde jako samostatná položka.
     *
     * @return array<string, string>|null
     */
    private function part(Role $role, Block $block): ?array
    {
        return match (true) {
            $block instanceof Text => ['type' => $role === Role::User ? 'input_text' : 'output_text', 'text' => $block->text],
            $block instanceof Image => ['type' => 'input_image', 'image_url' => $this->images->dataUrl($block), 'detail' => 'auto'],
            default => null,
        };
    }

    private function item(Block $block): mixed
    {
        return match (true) {
            $block instanceof ToolCall => ['type' => 'function_call', 'call_id' => $block->id, 'name' => $block->name, 'arguments' => $block->inputJson],
            $block instanceof ToolResult => ['type' => 'function_call_output', 'call_id' => $block->toolCallId, 'output' => ToolOutput::text($block)],
            // Položka jiného formátu by poskytovatel odmítl.
            $block instanceof OpaqueBlock => $block->belongsTo(self::FORMAT) ? JsonObject::decode($block->json, 'Blok odpovědi') : null,
            default => throw ModelFailed::because(sprintf('Blok `%s` překladač neumí.', $block::kind())),
        };
    }

    /**
     * @param  list<array<string, string>>  $parts
     * @return list<array<string, mixed>>
     */
    private static function message(Role $role, array $parts): array
    {
        return $parts === [] ? [] : [['type' => 'message', 'role' => $role->value, 'content' => $parts]];
    }
}
