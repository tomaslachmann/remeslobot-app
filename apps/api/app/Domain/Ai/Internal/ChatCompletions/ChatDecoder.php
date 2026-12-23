<?php

namespace App\Domain\Ai\Internal\ChatCompletions;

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

/** Přeloží průběžné delty, volání funkcí a kumulativní usage do portu. */
final class ChatDecoder implements Decoder
{
    /** Druhy chyby (`error.type`), po kterých totéž volání později projít může: výpadek, ne odmítnutý request (#83). */
    private const array OUTAGES = ['server_error', 'rate_limit_error', 'service_unavailable'];

    /** @var array<int, array{id: string, name: string, arguments: list<string>, block: int, started: bool}> */
    private array $calls = [];

    private int $part = 0;

    private bool $toolsFinished = false;

    private ?stdClass $thinking = null;

    public function __construct(private readonly ReplyAssembler $reply, private readonly string $model) {}

    public function add(SseEvent $event): void
    {
        if (trim($event->data) === '[DONE]') {
            return;
        }
        $data = $event->json();
        $usage = JsonFields::optionalObject($data, 'usage');
        if ($usage !== null) {
            $this->usage($usage);
        }
        $error = JsonFields::optionalObject($data, 'error');
        if ($error !== null) {
            $outage = in_array(JsonFields::optionalString($error, 'type'), self::OUTAGES, true);

            throw $outage ? ModelFailed::unavailable(JsonFields::string($error, 'message')) : ModelFailed::because(JsonFields::string($error, 'message'));
        }
        $choices = JsonFields::values($data, 'choices');
        foreach ($choices as $choice) {
            if (! $choice instanceof stdClass || JsonFields::int($choice, 'index') !== 0) {
                throw ModelFailed::because('Stream obsahuje neplatnou nebo další variantu odpovědi.');
            }
            $delta = JsonFields::optionalObject($choice, 'delta');
            if ($delta !== null) {
                $this->delta($delta);
            }
            $reason = JsonFields::optionalString($choice, 'finish_reason');
            if ($reason !== null) {
                if ($reason === 'error') {
                    throw ModelFailed::because('Poskytovatel ukončil stream chybou.');
                }
                $this->flushThinking();
                $this->finishCalls();
                $this->reply->stop(match ($reason) {
                    'stop' => StopReason::EndTurn,
                    'tool_calls', 'function_call' => StopReason::ToolCall,
                    'length', 'model_length' => StopReason::MaxTokens,
                    'content_filter' => StopReason::Refused,
                    default => self::unknown($reason),
                });
            }
        }
    }

    private function delta(stdClass $delta): void
    {
        $content = $delta->content ?? null;
        if (is_string($content)) {
            $this->flushThinking();
            $this->reply->text($this->part, $content);
        } elseif (is_array($content) && array_is_list($content)) {
            foreach ($content as $chunk) {
                if (! $chunk instanceof stdClass) {
                    throw ModelFailed::because('Neplatný obsah streamu.');
                }
                $type = JsonFields::string($chunk, 'type');
                if ($type === 'thinking') {
                    $this->appendThinking($chunk);
                } elseif ($type === 'text') {
                    $this->flushThinking();
                    $this->reply->text($this->part, JsonFields::string($chunk, 'text'));
                } else {
                    $this->flushThinking();
                    $this->part++;
                    $this->reply->opaque($this->part++, new OpaqueBlock(JsonObject::encode($chunk), ChatTranslator::FORMAT, $this->model));
                }
            }
        } elseif ($content !== null) {
            throw ModelFailed::because('Neplatný obsah streamu.');
        }
        $calls = isset($delta->tool_calls) ? JsonFields::values($delta, 'tool_calls') : [];
        foreach ($calls as $call) {
            if (! $call instanceof stdClass) {
                throw ModelFailed::because('Neplatné volání nástroje ve streamu.');
            }
            $index = $this->callIndex($call);
            if (! isset($this->calls[$index])) {
                $this->flushThinking();
                $block = ++$this->part;
                $this->part++;
                $this->calls[$index] = ['id' => '', 'name' => '', 'arguments' => [], 'block' => $block, 'started' => false];
            }
            $id = JsonFields::optionalString($call, 'id');
            if ($id !== null && $id !== $this->calls[$index]['id']) {
                if ($this->calls[$index]['started']) {
                    throw ModelFailed::because('ID zahájeného volání se změnilo.');
                }
                $this->calls[$index]['id'] .= $id;
            }
            $function = JsonFields::optionalObject($call, 'function');
            if ($function !== null) {
                $name = JsonFields::optionalString($function, 'name');
                if ($name !== null && $name !== $this->calls[$index]['name']) {
                    if ($this->calls[$index]['started']) {
                        throw ModelFailed::because('Jméno zahájeného volání se změnilo.');
                    }
                    $this->calls[$index]['name'] .= $name;
                }
                $arguments = $function->arguments ?? null;
                if ($arguments instanceof stdClass) {
                    $arguments = JsonObject::encode($arguments);
                }
                if ($arguments !== null && ! is_string($arguments)) {
                    throw ModelFailed::because('Neplatné argumenty volání nástroje.');
                }
                if ($arguments !== null) {
                    $this->calls[$index]['arguments'][] = $arguments;
                }
            }
            $this->streamCall($index);
        }
    }

    private function callIndex(stdClass $call): int
    {
        $index = JsonFields::optionalInt($call, 'index');
        if ($index !== null) {
            return $index;
        }
        $id = JsonFields::optionalString($call, 'id');
        if ($id !== null && $id !== '') {
            foreach ($this->calls as $knownIndex => $known) {
                if ($known['id'] === $id) {
                    return $knownIndex;
                }
            }

            return $this->calls === [] ? 0 : max(array_keys($this->calls)) + 1;
        }
        if ($this->calls === []) {
            return 0;
        }
        if (count($this->calls) === 1) {
            return array_key_first($this->calls);
        }
        throw ModelFailed::because('Nejednoznačná delta paralelního volání bez indexu.');
    }

    private function appendThinking(stdClass $chunk): void
    {
        $parts = JsonFields::values($chunk, 'thinking');
        if ($this->thinking === null) {
            $this->thinking = clone $chunk;

            return;
        }
        $this->thinking->thinking = [...JsonFields::values($this->thinking, 'thinking'), ...$parts];
        foreach (get_object_vars($chunk) as $key => $value) {
            if ($key !== 'thinking' && $key !== 'type') {
                $this->thinking->{$key} = $value;
            }
        }
    }

    private function flushThinking(): void
    {
        if ($this->thinking === null) {
            return;
        }
        $this->part++;
        $this->reply->opaque($this->part++, new OpaqueBlock(JsonObject::encode($this->thinking), ChatTranslator::FORMAT, $this->model));
        $this->thinking = null;
    }

    private function streamCall(int $index): void
    {
        $call = &$this->calls[$index];
        if (! $call['started'] && $call['id'] !== '' && $call['name'] !== '') {
            $this->reply->toolCallStart($call['block'], $call['id'], $call['name']);
            $call['started'] = true;
        }
        if ($call['started']) {
            foreach ($call['arguments'] as $piece) {
                $this->reply->toolCallDelta($call['block'], $piece);
            }
            $call['arguments'] = [];
        }
    }

    private function finishCalls(): void
    {
        if ($this->toolsFinished) {
            return;
        }
        $this->toolsFinished = true;
        ksort($this->calls);
        foreach ($this->calls as $call) {
            if (! $call['started']) {
                throw ModelFailed::because('Neúplné volání nástroje ve streamu.');
            }
            $this->reply->toolCallEnd($call['block']);
        }
    }

    private static function unknown(string $reason): StopReason
    {
        SafeLog::warning('Mistral vrátil neznámý důvod konce odpovědi.', ['reason' => $reason]);

        return StopReason::Unknown;
    }

    private function usage(stdClass $usage): void
    {
        $input = JsonFields::int($usage, 'prompt_tokens');
        $output = JsonFields::int($usage, 'completion_tokens');
        $details = JsonFields::optionalObject($usage, 'prompt_tokens_details');
        $cached = $details === null ? 0 : (JsonFields::optionalInt($details, 'cached_tokens') ?? 0);
        if ($cached > $input || min($input, $output, $cached) < 0) {
            throw ModelFailed::because('Neplatná spotřeba tokenů.');
        }
        $this->reply->usage(new Usage(inputTokens: $input - $cached, outputTokens: $output, cacheReadTokens: $cached));
    }

    public function finish(): Reply
    {
        return $this->reply->reply();
    }
}
