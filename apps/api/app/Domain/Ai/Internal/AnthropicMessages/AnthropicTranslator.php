<?php

namespace App\Domain\Ai\Internal\AnthropicMessages;

use App\Domain\Ai\Block;
use App\Domain\Ai\CacheLifetime;
use App\Domain\Ai\Effort;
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
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\ToolUse;

/**
 * Překladač Anthropic Messages API (Claude přes Messages API). Odpověď se vždy streamuje
 * (SSE), čte ji {@see AnthropicDecoder}.
 *
 * Pole `Promptu`: strict nástroj → `strict`, schéma odpovědi a úsilí → `output_config`,
 * přemýšlení → `thinking` podle modelu ({@see ThinkingModes}), bez paralelních volání →
 * `tool_choice.disable_parallel_tool_use`, nástroje bez volání → `tool_choice: none`, stabilní
 * prefix → `cache_control` s životností segmentu (krátká cache, nebo hodinová u vrstvy 4).
 */
final readonly class AnthropicTranslator implements Translator
{
    public const string FORMAT = 'anthropic-messages';

    /** Verze API, kterou posílalo i dřívější SDK. */
    private const string VERSION = '2026-10-21';

    /** Nejvíc breakpointů cache v jednom requestu. */
    private const int MAX_CACHE_BREAKPOINTS = 4;

    public function __construct(
        private string $model,
        private int $maxTokens,
        private Images $images,
    ) {}

    /**
     * @throws ModelFailed když model nastavené přemýšlení neumí (před odesláním requestu)
     */
    public function request(Prompt $prompt): ProviderRequest
    {
        $thinking = ThinkingModes::param($this->model, $prompt->thinking, $prompt->effort);
        $body = array_filter([
            'model' => $this->model,
            'max_tokens' => $prompt->maxTokens ?? $this->maxTokens,
            'stream' => true,
            'system' => self::system($prompt),
            'messages' => array_values(array_filter(array_map($this->message(...), $prompt->messages))),
            'tools' => $prompt->tools === [] ? null : array_map(self::tool(...), $prompt->tools),
            'tool_choice' => self::toolChoice($prompt),
            'thinking' => $thinking,
            'output_config' => array_filter([
                'effort' => $prompt->effort?->value,
                'format' => $prompt->outputSchema === null ? null : ['type' => 'json_schema', 'schema' => JsonObject::decode($prompt->outputSchema->schema, 'Schéma odpovědi')],
            ], fn (mixed $value) => $value !== null) ?: null,
        ], fn (mixed $value) => $value !== null);

        return new ProviderRequest('v1/messages', ['anthropic-version' => self::VERSION], JsonObject::encode($body));
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort): void
    {
        self::assertModelSupports($this->model, $thinking, $effort);
    }

    /**
     * Totéž jen podle ID modelu, bez obrázků a limitu tokenů: kontrola režimů při startu aplikace
     * (#345) nesmí záviset na konfiguraci, která se schopnostmi nesouvisí (review #373 S2).
     *
     * @throws ModelFailed když model kombinaci neumí
     */
    public static function assertModelSupports(string $model, Thinking $thinking, ?Effort $effort): void
    {
        ThinkingModes::param($model, $thinking, $effort);
    }

    public function decoder(ReplyAssembler $reply, Prompt $prompt): Decoder
    {
        return new AnthropicDecoder($reply, $this->model, self::usesLongCache($prompt));
    }

    /**
     * Volba nástroje: bez volání `none` (nástroje v requestu zůstanou kvůli historii a cache), bez
     * paralelních volání `auto` s `disable_parallel_tool_use`, jinak výchozí.
     *
     * @return array<string, mixed>|null
     */
    private static function toolChoice(Prompt $prompt): ?array
    {
        return match (true) {
            $prompt->tools === [] => null,
            $prompt->toolUse === ToolUse::None => ['type' => 'none'],
            $prompt->parallelToolCalls => null,
            default => ['type' => 'auto', 'disable_parallel_tool_use' => true],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function tool(Tool $tool): array
    {
        return array_filter([
            'name' => $tool->name,
            'description' => $tool->description,
            'input_schema' => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'),
            'strict' => $tool->strict ?: null,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * Systém jako text, nebo bloky, když má stabilní prefix: breakpoint cache dostane konec
     * každého segmentu prefixu (nejvýš posledních {@see self::MAX_CACHE_BREAKPOINTS}). Nástroje
     * jsou v requestu před systémem, cache je tedy pokrývá taky.
     *
     * API vyžaduje, aby delší cache byla před kratší (1h záznam nesmí následovat po 5min).
     * Breakpoint proto dostane životnost nejdelšího segmentu od sebe dál: krátký segment před
     * dlouhou vrstvou firmy se cachuje také na hodinu, ale zůstane samostatným čtecím bodem.
     *
     * @return string|list<array<string, mixed>>|null
     */
    private static function system(Prompt $prompt): string|array|null
    {
        if ($prompt->stablePrefix === []) {
            return $prompt->system === '' ? null : $prompt->system;
        }

        $lifetimes = self::breakpointLifetimes($prompt);
        $blocks = array_map(fn (PrefixSegment $segment, int $index) => [
            'type' => 'text',
            'text' => $segment->text,
            ...(isset($lifetimes[$index]) ? ['cache_control' => self::cacheControl($lifetimes[$index])] : []),
        ], $prompt->stablePrefix, array_keys($prompt->stablePrefix));

        return $prompt->system === '' ? $blocks : [...$blocks, ['type' => 'text', 'text' => $prompt->system]];
    }

    /**
     * Životnost breakpointů: index segmentu => životnost nejdelšího segmentu od něj dál
     * (jen z posledních {@see self::MAX_CACHE_BREAKPOINTS}).
     *
     * @return array<int, CacheLifetime>
     */
    private static function breakpointLifetimes(Prompt $prompt): array
    {
        $lifetimes = [];
        $later = CacheLifetime::Short;

        foreach (array_reverse(array_slice(array_keys($prompt->stablePrefix), -self::MAX_CACHE_BREAKPOINTS)) as $index) {
            if ($prompt->stablePrefix[$index]->lifetime === CacheLifetime::Long) {
                $later = CacheLifetime::Long;
            }

            $lifetimes[$index] = $later;
        }

        return $lifetimes;
    }

    private static function usesLongCache(Prompt $prompt): bool
    {
        return in_array(CacheLifetime::Long, self::breakpointLifetimes($prompt), true);
    }

    /**
     * @return array{type: 'ephemeral', ttl?: '1h'}
     */
    private static function cacheControl(CacheLifetime $lifetime): array
    {
        return [
            'type' => 'ephemeral',
            ...($lifetime === CacheLifetime::Long ? ['ttl' => '1h'] : []),
        ];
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
            // Blok jiného formátu by poskytovatel odmítl; co cílový model neumí číst, zahodí API samo.
            $block instanceof OpaqueBlock => $block->belongsTo(self::FORMAT) ? JsonObject::decode($block->json, 'Blok odpovědi') : null,
            default => throw ModelFailed::because(sprintf('Blok `%s` překladač neumí.', $block::kind())),
        };
    }
}
