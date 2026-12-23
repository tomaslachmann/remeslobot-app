<?php

namespace App\Domain\Ai\Internal\AnthropicMessages;

use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Provider\Decoder;
use App\Domain\Ai\Internal\Provider\ReplyAssembler;
use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Usage;
use App\Support\Logging\SafeLog;
use stdClass;

/**
 * Stream Messages API (SSE) → kanonická odpověď. Text a volání nástrojů skládá
 * {@see ReplyAssembler}; bloky, kterým doména nerozumí (přemýšlení, serverové nástroje, nový
 * typ), drží tady tak, jak přišly, doplní do nich delty a vrátí je jako {@see OpaqueBlock}.
 * Události se dekódují bez asociativních polí, takže `{}` v bloku zůstane objektem.
 */
final class AnthropicDecoder implements Decoder
{
    /** Druhy chyby (`error.type`), po kterých totéž volání později projít může: výpadek, ne odmítnutý request (#83). */
    private const array OUTAGES = ['overloaded_error', 'api_error', 'rate_limit_error', 'timeout_error'];

    /** Delty, které se připojí k textovému poli neprůhledného bloku: typ delty => pole. */
    private const array APPENDED = [
        'text_delta' => 'text',
        'thinking_delta' => 'thinking',
        'signature_delta' => 'signature',
    ];

    /** Důvody zastavení API => doménové. `pause_turn` jen u serverových nástrojů, které nepoužíváme. */
    private const array STOP_REASONS = [
        'end_turn' => StopReason::EndTurn,
        'stop_sequence' => StopReason::EndTurn,
        'tool_use' => StopReason::ToolCall,
        'max_tokens' => StopReason::MaxTokens,
        'refusal' => StopReason::Refused,
        'model_context_window_exceeded' => StopReason::ContextExceeded,
        'pause_turn' => StopReason::Unknown,
    ];

    /** @var array<int, string> typ bloku podle indexu */
    private array $types = [];

    /** @var array<int, stdClass> neprůhledné bloky ve tvaru API, jak přišly */
    private array $opaque = [];

    /** @var array<int, array<string, list<string>>> kousky textových polí neprůhledného bloku */
    private array $pieces = [];

    /** @var array<int, list<string>> kousky vstupu neprůhledného bloku z `input_json_delta` */
    private array $inputs = [];

    /** Dosud známá spotřeba; `message_delta` ji průběžně nahrazuje. */
    private Usage $usage;

    public function __construct(
        private readonly ReplyAssembler $reply,
        private readonly string $model,
        /** request mohl zapsat i hodinovou cache; bez rozpadu se do ní počítá zbytek */
        private readonly bool $longCache = false,
    ) {
        $this->usage = new Usage;
    }

    public function add(SseEvent $event): void
    {
        $data = $event->json();

        match (JsonFields::string($data, 'type')) {
            'message_start' => $this->usage(JsonFields::object(JsonFields::object($data, 'message'), 'usage')),
            'content_block_start' => $this->start(JsonFields::int($data, 'index'), JsonFields::object($data, 'content_block')),
            'content_block_delta' => $this->delta(JsonFields::int($data, 'index'), JsonFields::object($data, 'delta')),
            'content_block_stop' => $this->stop(JsonFields::int($data, 'index')),
            'message_delta' => $this->messageDelta($data),
            'error' => throw self::failure(JsonFields::object($data, 'error')),
            // ping, message_stop a události, které API přidá později
            default => null,
        };
    }

    /**
     * Chyba ohlášená uvnitř streamu. Přetížení, chyba serveru, limit a timeout poskytovatele jsou výpadek (#83):
     * totéž volání později projít může, stejně jako po stavu 5xx nebo 429 před streamem.
     */
    private static function failure(stdClass $error): ModelFailed
    {
        $message = JsonFields::string($error, 'message');

        return in_array(JsonFields::optionalString($error, 'type'), self::OUTAGES, true) ? ModelFailed::unavailable($message) : ModelFailed::because($message);
    }

    public function finish(): Reply
    {
        $stopReason = $this->reply->stopReason();
        // Odpověď useknutá jiným důvodem než voláním nástroje nebo koncem může mít poslední blok nedokončený.
        $cut = ! in_array($stopReason, [StopReason::ToolCall, StopReason::EndTurn], true);

        foreach ($this->opaque as $index => $block) {
            $finished = $this->finishOpaque($index, $block, $cut);

            if ($finished !== null) {
                $this->reply->opaque($index, $finished);
            }
        }

        $this->reply->usage($this->usage);

        return $this->reply->reply();
    }

    private function usage(stdClass $usage): void
    {
        [$write5m, $write1h] = $this->cacheWrites(
            JsonFields::optionalInt($usage, 'cache_creation_input_tokens') ?? 0,
            JsonFields::optionalObject($usage, 'cache_creation'),
        );

        $this->usage = new Usage(
            inputTokens: JsonFields::int($usage, 'input_tokens'),
            outputTokens: JsonFields::int($usage, 'output_tokens'),
            cacheReadTokens: JsonFields::optionalInt($usage, 'cache_read_input_tokens') ?? 0,
            cacheWriteShortTokens: $write5m,
            cacheWriteLongTokens: $write1h,
        );
        $this->reply->usage($this->usage);
    }

    /**
     * Zápis do cache podle životnosti z rozpadu `usage.cache_creation`: 5min zápis je krátká
     * a hodinový dlouhá cache domény (`CacheLifetime`); převod je jen tady (#754). Když rozpad
     * chybí nebo je neúplný, zbytek do součtu patří do hodinové cache, pokud ji request mohl
     * zapsat; jinak do krátké. Hodinový zápis je dražší, útrata se tak nepodhodnotí.
     *
     * @return array{0: int, 1: int} zápis do krátké a hodinové cache
     */
    private function cacheWrites(int $total, ?stdClass $creation): array
    {
        if ($creation === null) {
            return $this->longCache ? [0, $total] : [$total, 0];
        }

        $write5m = JsonFields::optionalInt($creation, 'ephemeral_5m_input_tokens') ?? 0;
        $write1h = JsonFields::optionalInt($creation, 'ephemeral_1h_input_tokens') ?? 0;
        $missing = $total - $write5m - $write1h;

        if ($missing <= 0) {
            return [$write5m, $write1h];
        }

        if ($this->longCache) {
            $write1h += $missing;
        } else {
            $write5m += $missing;
        }

        SafeLog::warning('Anthropic neposlal úplný rozpad zápisu do cache, zbytek dopočten.', [
            'total' => $total,
            'write_5m' => $write5m,
            'write_1h' => $write1h,
            'long_cache' => $this->longCache,
        ]);

        return [$write5m, $write1h];
    }

    private function start(int $index, stdClass $block): void
    {
        $type = JsonFields::string($block, 'type');
        $this->types[$index] = $type;

        if ($type === 'text') {
            $this->reply->text($index, JsonFields::string($block, 'text'));
        } elseif ($type === 'tool_use') {
            $this->reply->toolCallStart($index, JsonFields::string($block, 'id'), JsonFields::string($block, 'name'));
        } else {
            $this->opaque[$index] = $block;

            foreach (self::APPENDED as $field) {
                if (is_string($block->{$field} ?? null)) {
                    $this->pieces[$index][$field] = [$block->{$field}];
                }
            }
        }
    }

    private function delta(int $index, stdClass $delta): void
    {
        $block = $this->types[$index] ?? throw ModelFailed::because("delta pro neznámý blok {$index}.");
        $type = JsonFields::string($delta, 'type');
        $field = self::APPENDED[$type] ?? null;

        if ($block === 'text' && $type === 'text_delta') {
            $this->reply->text($index, JsonFields::string($delta, 'text'));
        } elseif ($block === 'tool_use' && $type === 'input_json_delta') {
            $this->reply->toolCallDelta($index, JsonFields::string($delta, 'partial_json'));
        } elseif ($block === 'text' && $type === 'citations_delta') {
            // Citace textu doména nedrží.
        } elseif (isset($this->opaque[$index]) && $type === 'input_json_delta') {
            $this->inputs[$index][] = JsonFields::string($delta, 'partial_json');
        } elseif (isset($this->opaque[$index]) && $field !== null) {
            // Textová delta do jiného než textového bloku patří bloku, volajícímu se nestreamuje.
            $this->pieces[$index][$field][] = JsonFields::string($delta, $field);
        } elseif (isset($this->opaque[$index]) && $type === 'citations_delta') {
            $citations = $this->opaque[$index]->citations ?? null;
            $this->opaque[$index]->citations = [...(is_array($citations) ? $citations : []), $delta->citation ?? null];
        } else {
            SafeLog::warning('Anthropic poslal deltu, kterou překladač nezná.', ['type' => $type, 'block' => $block]);
        }
    }

    private function stop(int $index): void
    {
        if (($this->types[$index] ?? null) === 'tool_use') {
            $this->reply->toolCallEnd($index);
        }
    }

    private function messageDelta(stdClass $data): void
    {
        $reason = JsonFields::optionalString(JsonFields::object($data, 'delta'), 'stop_reason');
        if ($reason !== null) {
            $this->reply->stop(self::stopReason($reason));
        }
        $usage = JsonFields::object($data, 'usage');
        $write5m = $this->usage->cacheWriteShortTokens;
        $write1h = $this->usage->cacheWriteLongTokens;
        $total = JsonFields::optionalInt($usage, 'cache_creation_input_tokens');
        $creation = JsonFields::optionalObject($usage, 'cache_creation');

        // Údaje v `message_delta` jsou kumulativní. Rozpad nahradí hodnoty z `message_start`;
        // samotný součet bez rozpadu se použije, jen když je vyšší než dosud známý zápis.
        if ($creation !== null) {
            [$write5m, $write1h] = $this->cacheWrites($total ?? ($write5m + $write1h), $creation);
        } elseif ($total !== null && $total > $write5m + $write1h) {
            $delta = $total - $write5m - $write1h;

            if ($this->longCache) {
                $write1h += $delta;
            } else {
                $write5m += $delta;
            }
        }

        $this->usage = new Usage(
            inputTokens: JsonFields::optionalInt($usage, 'input_tokens') ?? $this->usage->inputTokens,
            outputTokens: JsonFields::int($usage, 'output_tokens'),
            cacheReadTokens: JsonFields::optionalInt($usage, 'cache_read_input_tokens') ?? $this->usage->cacheReadTokens,
            cacheWriteShortTokens: $write5m,
            cacheWriteLongTokens: $write1h,
        );
        $this->reply->usage($this->usage);
    }

    private static function stopReason(string $value): StopReason
    {
        if (! isset(self::STOP_REASONS[$value])) {
            // Nový důvod od poskytovatele nesmí zahodit odpověď, která přišla celá.
            SafeLog::warning('Anthropic vrátil neznámý důvod zastavení.', ['stop_reason' => $value]);
        }

        return self::STOP_REASONS[$value] ?? StopReason::Unknown;
    }

    /**
     * Hotový neprůhledný blok, nebo `null`, když ho nejde v dalším kole poslat zpátky.
     */
    private function finishOpaque(int $index, stdClass $block, bool $cut): ?OpaqueBlock
    {
        foreach ($this->pieces[$index] ?? [] as $field => $pieces) {
            $block->{$field} = implode('', $pieces);
        }

        // Přemýšlení bez podpisu by API v dalším kole odmítlo.
        if ($cut && $this->types[$index] === 'thinking' && ($block->signature ?? '') === '') {
            return null;
        }

        if (isset($this->inputs[$index])) {
            $input = implode('', $this->inputs[$index]);

            if ($cut && ! JsonObject::isComplete($input)) {
                return null;
            }

            $block->input = trim($input) === '' ? new stdClass : json_decode($input, flags: JSON_THROW_ON_ERROR);
        }

        return new OpaqueBlock(JsonObject::encode($block), AnthropicTranslator::FORMAT, $this->model);
    }
}
