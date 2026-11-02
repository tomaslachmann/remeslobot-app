<?php

namespace App\Domain\Ai\Internal\OpenAiResponses;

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
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;

/**
 * Překladač OpenAI Responses API (Azure OpenAI; Responses kvůli zpětnému posílání reasoning
 * položek). Rozhovor jde jako seznam položek: zpráva, volání funkce, výstup funkce, reasoning.
 * Bez uložení u poskytovatele (`store: false`), reasoning se proto posílá zašifrovaný zpátky.
 * Odpověď se streamuje (SSE), čte ji {@see OpenAiDecoder}.
 */
final readonly class OpenAiTranslator implements Translator
{
    public const string FORMAT = 'openai-responses';

    private const array EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'];

    /** Výsledek nástroje s chybou: Responses API nemá příznak chyby, nese ho text. */
    private const string ERROR_PREFIX = 'Chyba nástroje: ';

    /**
     * @param  string|null  $effort  úsilí přemýšlení; `null` = výchozí hodnota modelu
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
            'instructions' => $prompt->system === '' ? null : $prompt->system,
            'input' => $this->items($prompt->messages),
            'tools' => $prompt->tools === [] ? null : array_map(fn (Tool $tool) => [
                'type' => 'function',
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'),
                'strict' => false,
            ], $prompt->tools),
            'max_output_tokens' => $prompt->maxTokens ?? $this->maxTokens,
            'reasoning' => $this->effort === null ? null : ['effort' => $this->effort],
            'include' => ['reasoning.encrypted_content'],
            'store' => false,
            'stream' => true,
        ], fn (mixed $value) => $value !== null);

        return new ProviderRequest('responses', [], JsonObject::encode($body));
    }

    public function decoder(ReplyAssembler $reply): Decoder
    {
        return new OpenAiDecoder($reply, $this->model);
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
            $block instanceof Image => ['type' => 'input_image', 'image_url' => "data:{$block->mediaType};base64,{$this->images->base64($block)}", 'detail' => 'auto'],
            default => null,
        };
    }

    private function item(Block $block): mixed
    {
        return match (true) {
            $block instanceof ToolCall => ['type' => 'function_call', 'call_id' => $block->id, 'name' => $block->name, 'arguments' => $block->inputJson],
            $block instanceof ToolResult => ['type' => 'function_call_output', 'call_id' => $block->toolCallId, 'output' => ($block->isError ? self::ERROR_PREFIX : '').$block->content],
            // Položka jiného formátu nebo modelu by poskytovatel odmítl.
            $block instanceof OpaqueBlock => $block->belongsTo(self::FORMAT, $this->model) ? JsonObject::decode($block->json, 'Blok odpovědi') : null,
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
