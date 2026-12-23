<?php

namespace App\Domain\Ai\Internal\OpenAiResponses;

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
 * Stream Responses API (SSE) → kanonická odpověď. Položky se skládají podle `output_index`:
 * id volání (`call_id`) a jméno funkce přijdou jen v `response.output_item.added`, kousky
 * argumentů nesou jen index. Reasoning a položky, kterým doména nerozumí, vrátí celé
 * z `response.output_item.done` jako {@see OpaqueBlock}.
 */
final class OpenAiDecoder implements Decoder
{
    /** Kódy chyby (`code`), po kterých totéž volání později projít může: výpadek, ne odmítnutý request (#83). */
    private const array OUTAGES = ['server_error', 'rate_limit_exceeded'];

    /** Důvody neúplné odpovědi (`incomplete_details.reason`) => doménové. */
    private const array INCOMPLETE = [
        'max_output_tokens' => StopReason::MaxTokens,
        'content_filter' => StopReason::Refused,
    ];

    /** Položky, které skládá {@see ReplyAssembler} po částech; ostatní jsou neprůhledné. */
    private const array ASSEMBLED = ['message', 'function_call'];

    private bool $calledTools = false;

    private bool $refused = false;

    public function __construct(
        private readonly ReplyAssembler $reply,
        private readonly string $model,
    ) {}

    public function add(SseEvent $event): void
    {
        $data = $event->json();

        match (JsonFields::string($data, 'type')) {
            'response.output_item.added' => $this->added(JsonFields::int($data, 'output_index'), JsonFields::object($data, 'item')),
            'response.output_text.delta' => $this->reply->text(JsonFields::int($data, 'output_index'), JsonFields::string($data, 'delta'), JsonFields::int($data, 'content_index')),
            'response.refusal.delta' => $this->refusal(JsonFields::int($data, 'output_index'), JsonFields::string($data, 'delta'), JsonFields::int($data, 'content_index')),
            'response.function_call_arguments.delta' => $this->reply->toolCallDelta(JsonFields::int($data, 'output_index'), JsonFields::string($data, 'delta')),
            'response.output_item.done' => $this->done(JsonFields::int($data, 'output_index'), JsonFields::object($data, 'item')),
            'response.created', 'response.in_progress' => $this->observeUsage(JsonFields::object($data, 'response')),
            'response.completed', 'response.incomplete' => $this->finished(JsonFields::object($data, 'response')),
            'response.failed' => $this->failed(JsonFields::object($data, 'response')),
            'error' => throw self::failure($data),
            // created, in_progress, content_part, *.done a události, které API přidá později
            default => null,
        };
    }

    public function finish(): Reply
    {
        return $this->reply->reply();
    }

    private function added(int $index, stdClass $item): void
    {
        if (JsonFields::string($item, 'type') !== 'function_call') {
            return;
        }

        $this->calledTools = true;
        $this->reply->toolCallStart($index, JsonFields::string($item, 'call_id'), JsonFields::string($item, 'name'));
        $this->reply->toolCallDelta($index, is_string($item->arguments ?? null) ? $item->arguments : '');
    }

    private function refusal(int $index, string $delta, int $part): void
    {
        $this->refused = true;
        $this->reply->text($index, $delta, $part);
    }

    private function done(int $index, stdClass $item): void
    {
        $type = JsonFields::string($item, 'type');

        if ($type === 'function_call') {
            $this->reply->toolCallEnd($index);
        } elseif (! in_array($type, self::ASSEMBLED, true)) {
            $this->reply->opaque($index, new OpaqueBlock(JsonObject::encode($item), OpenAiTranslator::FORMAT, $this->model));
        }
    }

    private function finished(stdClass $response): void
    {
        $status = JsonFields::string($response, 'status');
        $reason = (JsonFields::optionalObject($response, 'incomplete_details') ?? new stdClass)->reason ?? null;

        $this->reply->stop(match (true) {
            $status === 'completed' && $this->calledTools => StopReason::ToolCall,
            $status === 'completed' => $this->refused ? StopReason::Refused : StopReason::EndTurn,
            default => (is_string($reason) ? self::INCOMPLETE[$reason] ?? null : null) ?? self::unknown($status, $reason),
        });

        $this->observeUsage($response);
    }

    private function failed(stdClass $response): never
    {
        $this->observeUsage($response);

        throw self::failure(JsonFields::object($response, 'error'));
    }

    /** Chyba ohlášená uvnitř streamu; chyba serveru a limit poskytovatele jsou výpadek (#83), totéž volání později projít může. */
    private static function failure(stdClass $error): ModelFailed
    {
        $message = JsonFields::string($error, 'message');

        return in_array(JsonFields::optionalString($error, 'code'), self::OUTAGES, true) ? ModelFailed::unavailable($message) : ModelFailed::because($message);
    }

    private function observeUsage(stdClass $response): void
    {
        $usage = JsonFields::optionalObject($response, 'usage');

        if ($usage !== null) {
            $this->reply->usage(self::usage($usage));
        }
    }

    /**
     * Responses počítá čtení i zápis cache do vstupních tokenů a přemýšlení do výstupních;
     * doména má cache mimo vstup, přemýšlení ve výstupu. Dlouhou retenci (`prompt_cache_retention`)
     * zatím nemapujeme, proto zápis patří do krátké cache (#135, #754).
     */
    private static function usage(stdClass $usage): Usage
    {
        $details = JsonFields::optionalObject($usage, 'input_tokens_details') ?? new stdClass;
        $cacheRead = JsonFields::optionalInt($details, 'cached_tokens') ?? 0;
        $cacheWrite = JsonFields::optionalInt($details, 'cache_write_tokens') ?? 0;

        return new Usage(
            inputTokens: JsonFields::int($usage, 'input_tokens') - $cacheRead - $cacheWrite,
            outputTokens: JsonFields::int($usage, 'output_tokens'),
            cacheReadTokens: $cacheRead,
            cacheWriteShortTokens: $cacheWrite,
        );
    }

    private static function unknown(string $status, mixed $reason): StopReason
    {
        // Nový důvod od poskytovatele nesmí zahodit odpověď, která přišla.
        SafeLog::warning('OpenAI vrátil neznámý důvod konce odpovědi.', ['status' => $status, 'reason' => $reason]);

        return StopReason::Unknown;
    }
}
