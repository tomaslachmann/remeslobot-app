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
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Stream Responses API (SSE) → kanonická odpověď. Položky se skládají podle `output_index`:
 * id volání (`call_id`) a jméno funkce přijdou jen v `response.output_item.added`, kousky
 * argumentů nesou jen index. Reasoning a položky, kterým doména nerozumí, vrátí celé
 * z `response.output_item.done` jako {@see OpaqueBlock}.
 */
final class OpenAiDecoder implements Decoder
{
    /** Důvody neúplné odpovědi (`incomplete_details.reason`) => doménové. */
    private const array INCOMPLETE = [
        'max_output_tokens' => StopReason::MaxTokens,
        'content_filter' => StopReason::Refused,
    ];

    /** Položky, které skládá {@see ReplyAssembler} po částech; ostatní jsou neprůhledné. */
    private const array ASSEMBLED = ['message', 'function_call'];

    private bool $calledTools = false;

    private bool $refused = false;

    private ?StopReason $stopReason = null;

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
            'response.completed', 'response.incomplete' => $this->finished(JsonFields::object($data, 'response')),
            'response.failed' => throw ModelFailed::because(JsonFields::string(JsonFields::object(JsonFields::object($data, 'response'), 'error'), 'message')),
            'error' => throw ModelFailed::because(JsonFields::string($data, 'message')),
            // created, in_progress, content_part, *.done a události, které API přidá později
            default => null,
        };
    }

    public function finish(): Reply
    {
        $this->reply->stop($this->stopReason ?? throw ModelFailed::because('stream skončil bez důvodu zastavení.'));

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

        $this->stopReason = match (true) {
            $status === 'completed' && $this->calledTools => StopReason::ToolCall,
            $status === 'completed' => $this->refused ? StopReason::Refused : StopReason::EndTurn,
            default => (is_string($reason) ? self::INCOMPLETE[$reason] ?? null : null) ?? self::unknown($status, $reason),
        };

        $usage = JsonFields::optionalObject($response, 'usage');

        if ($usage !== null) {
            $this->reply->usage(self::usage($usage));
        }
    }

    /**
     * Responses počítá čtení i zápis cache do vstupních tokenů a přemýšlení do výstupních;
     * doména má cache mimo vstup, přemýšlení ve výstupu.
     */
    private static function usage(stdClass $usage): Usage
    {
        $details = JsonFields::optionalObject($usage, 'input_tokens_details') ?? new stdClass;
        $cacheRead = JsonFields::optionalInt($details, 'cached_tokens') ?? 0;
        $cacheWrite = JsonFields::optionalInt($details, 'cache_write_tokens') ?? 0;

        return new Usage(
            JsonFields::int($usage, 'input_tokens') - $cacheRead - $cacheWrite,
            JsonFields::int($usage, 'output_tokens'),
            $cacheRead,
            $cacheWrite,
        );
    }

    private static function unknown(string $status, mixed $reason): StopReason
    {
        // Nový důvod od poskytovatele nesmí zahodit odpověď, která přišla.
        Log::warning('OpenAI vrátil neznámý důvod konce odpovědi.', ['status' => $status, 'reason' => $reason]);

        return StopReason::Unknown;
    }
}
