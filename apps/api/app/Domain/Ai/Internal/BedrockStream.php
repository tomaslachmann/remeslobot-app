<?php

namespace App\Domain\Ai\Internal;

use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\RawContentBlockStartEvent;
use Anthropic\Messages\RawMessageDeltaEvent;
use Anthropic\Messages\RawMessageStartEvent;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\Log;
use JsonException;
use JsonSerializable;
use stdClass;

/**
 * Poskládá streamované události Bedrocku do celé odpovědi. Každý blok se drží tak, jak přišel,
 * a delty se do něj doplňují; bloky, kterým doména nerozumí, tak jdou zpátky beze změny.
 * Kousky textu a vstupu sbírá a spojí až na konci.
 *
 * SDK události dekóduje do asociativních polí, takže prázdný objekt přímo v začátku bloku (mimo
 * delty) se sem dostane jako `[]`; vstup skládaný z delt zůstane surový a `{}` drží.
 *
 * Co tu selže, je selhání poskytovatele: {@see BedrockModel} to vrátí jako ModelFailed.
 */
final class BedrockStream
{
    /** Delty, které se připojí k textovému poli bloku: typ delty => pole. */
    private const array APPENDED = [
        'text_delta' => 'text',
        'thinking_delta' => 'thinking',
        'signature_delta' => 'signature',
    ];

    /** @var array<int, array<string, mixed>> bloky ve tvaru API, jak přišly */
    private array $blocks = [];

    /** @var array<int, array<string, list<string>>> kousky textových polí podle bloku a pole */
    private array $pieces = [];

    /** @var array<int, list<string>> kousky vstupu bloku z `input_json_delta` */
    private array $inputs = [];

    private ?string $stopReason = null;

    private int $inputTokens = 0;

    private int $outputTokens = 0;

    private int $cacheReadTokens = 0;

    private int $cacheWriteTokens = 0;

    /**
     * Zpracuje jednu událost streamu.
     *
     * @return string|null kousek textu odpovědi pro volajícího, když nějaký přišel
     */
    public function add(mixed $event): ?string
    {
        if ($event instanceof RawMessageStartEvent) {
            $usage = $event->message->usage;
            $this->inputTokens = $usage->inputTokens;
            $this->outputTokens = $usage->outputTokens;
            $this->cacheReadTokens = $usage->cacheReadInputTokens ?? 0;
            $this->cacheWriteTokens = $usage->cacheCreationInputTokens ?? 0;
        } elseif ($event instanceof RawContentBlockStartEvent) {
            $block = self::fields($event->contentBlock);
            $this->blocks[$event->index] = $block;

            foreach (self::APPENDED as $field) {
                if (is_string($block[$field] ?? null)) {
                    $this->pieces[$event->index][$field] = [$block[$field]];
                }
            }
        } elseif ($event instanceof RawContentBlockDeltaEvent) {
            return $this->delta($event->index, self::fields($event->delta));
        } elseif ($event instanceof RawMessageDeltaEvent) {
            $this->stopReason = $event->delta->stopReason;
            $this->outputTokens = $event->usage->outputTokens;
            $this->inputTokens = $event->usage->inputTokens ?? $this->inputTokens;
            $this->cacheReadTokens = $event->usage->cacheReadInputTokens ?? $this->cacheReadTokens;
            $this->cacheWriteTokens = $event->usage->cacheCreationInputTokens ?? $this->cacheWriteTokens;
        }

        return null;
    }

    public function reply(): Reply
    {
        if ($this->stopReason === null) {
            throw ModelFailed::because('Bedrock: stream skončil bez důvodu zastavení.');
        }

        ksort($this->blocks);
        $content = [];
        foreach ($this->blocks as $index => $block) {
            foreach ($this->pieces[$index] ?? [] as $field => $pieces) {
                $block[$field] = implode('', $pieces);
            }

            $finished = self::finish($block, isset($this->inputs[$index]) ? implode('', $this->inputs[$index]) : null, $this->stopReason);

            if ($finished !== null) {
                $content[] = $finished;
            }
        }

        return new Reply(
            $content,
            self::stopReason($this->stopReason),
            new Usage($this->inputTokens, $this->outputTokens, $this->cacheReadTokens, $this->cacheWriteTokens),
        );
    }

    /**
     * @param  array<string, mixed>  $delta
     */
    private function delta(int $index, array $delta): ?string
    {
        $block = $this->blocks[$index] ?? throw ModelFailed::because("Bedrock: delta pro neznámý blok {$index}.");
        $type = self::string($delta, 'type');
        $field = self::APPENDED[$type] ?? null;

        if ($type === 'input_json_delta') {
            $this->inputs[$index][] = self::string($delta, 'partial_json');
        } elseif ($field !== null) {
            $piece = self::string($delta, $field);
            $this->pieces[$index][$field][] = $piece;

            // Textová delta do jiného než textového bloku patří bloku, volajícímu se nestreamuje.
            return $type === 'text_delta' && $piece !== '' && self::string($block, 'type') === 'text' ? $piece : null;
        } elseif ($type === 'citations_delta') {
            $citations = $block['citations'] ?? null;
            $this->blocks[$index]['citations'] = [...(is_array($citations) ? $citations : []), $delta['citation'] ?? null];
        } else {
            Log::warning('Bedrock poslal deltu, kterou adaptér nezná.', ['type' => $type]);
        }

        return null;
    }

    /**
     * Hotový blok pro doménu, nebo `null`, když ho nejde vrátit (a v dalším kole poslat zpátky).
     *
     * @param  array<string, mixed>  $block
     * @param  string|null  $input  vstup z `input_json_delta`, když nějaký přišel
     */
    private static function finish(array $block, ?string $input, string $stopReason): Text|ToolCall|OpaqueBlock|null
    {
        // Odpověď useknutá jiným důvodem než voláním nástroje (max_tokens, okno,
        // odmítnutí, neznámý důvod) může mít poslední blok nedokončený.
        $cut = ! in_array($stopReason, ['tool_use', 'end_turn', 'stop_sequence'], true);

        switch (self::string($block, 'type')) {
            case 'text':
                // Prázdný textový blok by API v dalším kole odmítlo.
                $text = self::string($block, 'text');

                return $text === '' ? null : new Text($text);
            case 'tool_use':
                // Nedokončené volání nástroje nevracet; prázdný vstup u useknutí je taky nedokončený.
                if ($stopReason !== 'tool_use' && ! self::isFilledJson($input ?? '')) {
                    return null;
                }

                // Vstup, který není JSON objekt, odmítne `ToolCall`; volající dostane ModelFailed.
                return new ToolCall(self::string($block, 'id'), self::string($block, 'name'), trim($input ?? '') === '' ? '{}' : $input);
            case 'thinking':
                // Přemýšlení bez podpisu by API v dalším kole odmítlo.
                if ($cut && self::string($block, 'signature') === '') {
                    return null;
                }
        }

        // Přemýšlení a bloky, kterým adaptér nerozumí (nový typ, serverový nástroj), nesmí
        // zahodit celou odpověď: vrátí se tak, jak přišly, a v dalším kole se tak i pošlou zpátky.
        try {
            if ($input !== null) {
                if ($cut && ! self::isFilledJson($input)) {
                    return null;
                }

                $block['input'] = trim($input) === '' ? new stdClass : json_decode($input, flags: JSON_THROW_ON_ERROR);
            }

            return new OpaqueBlock(json_encode($block, JSON_THROW_ON_ERROR));
        } catch (JsonException $e) {
            throw ModelFailed::because('Bedrock: blok odpovědi nejde uložit.', $e);
        }
    }

    /**
     * Blok nebo delta ve tvaru API, jak přišly. Rozhoduje typ z dat, ne třída: neznámý typ
     * SDK napasuje na nejpodobnější třídu (blok s `id` třeba na ToolUseBlock), data ale
     * nechá beze změny.
     *
     * @return array<string, mixed>
     */
    private static function fields(mixed $sdk): array
    {
        $fields = $sdk instanceof JsonSerializable ? $sdk->jsonSerialize() : $sdk;

        if (! is_array($fields) && ! $fields instanceof stdClass) {
            throw ModelFailed::because('Bedrock: událost streamu není objekt.');
        }

        /** @var array<string, mixed> */
        return (array) $fields;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private static function string(array $fields, string $field): string
    {
        return is_string($fields[$field] ?? null) ? $fields[$field] : '';
    }

    private static function stopReason(string $value): StopReason
    {
        // Nový důvod od poskytovatele nesmí zahodit odpověď, která přišla celá.
        $reason = StopReason::tryFrom($value);

        if ($reason === null) {
            Log::warning('Bedrock vrátil neznámý důvod zastavení.', ['stop_reason' => $value]);
        }

        return $reason ?? StopReason::Unknown;
    }

    private static function isFilledJson(string $json): bool
    {
        return trim($json) !== '' && json_validate($json);
    }
}
