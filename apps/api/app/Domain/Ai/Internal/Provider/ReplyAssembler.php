<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallDelta;
use App\Domain\Ai\Stream\ToolCallEnd;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\Usage;

/**
 * Společné skládání odpovědi ze streamu pro všechny překladače. Bloky drží podle `index`
 * (pořadí bloku ve streamu poskytovatele), ne podle id: OpenAI posílá id a jméno volání jen
 * v prvním kousku. Kousky spojí až na konci a mezitím chystá události portu.
 */
final class ReplyAssembler
{
    /** @var array<string, array{index: int, part: int, text?: list<string>, id?: string, name?: string, input?: list<string>, block?: OpaqueBlock}> */
    private array $blocks = [];

    /** @var list<Event> události, které si ještě nikdo nevyzvedl */
    private array $events = [];

    private ?StopReason $stopReason = null;

    private Usage $usage;

    private ?Usage $observedUsage = null;

    public function __construct()
    {
        $this->usage = new Usage;
    }

    /**
     * Kousek textu. `$part` rozliší víc textových částí jednoho bloku (OpenAI `content_index`).
     */
    public function text(int $index, string $piece, int $part = 0): void
    {
        $this->blocks["{$index}:{$part}"] ??= ['index' => $index, 'part' => $part, 'text' => []];
        $this->blocks["{$index}:{$part}"]['text'][] = $piece;

        if ($piece !== '') {
            $this->events[] = new TextDelta($piece);
        }
    }

    public function toolCallStart(int $index, string $id, string $name): void
    {
        $this->blocks["{$index}:0"] = ['index' => $index, 'part' => 0, 'id' => $id, 'name' => $name, 'input' => []];
        $this->events[] = new ToolCallStart($id, $index, $name);
    }

    public function toolCallDelta(int $index, string $json): void
    {
        if (! isset($this->blocks["{$index}:0"]['input'])) {
            throw ModelFailed::because("kousek vstupu pro neznámé volání nástroje {$index}.");
        }

        $this->blocks["{$index}:0"]['input'][] = $json;

        if ($json !== '') {
            $this->events[] = new ToolCallDelta($index, $json);
        }
    }

    public function toolCallEnd(int $index): void
    {
        $this->events[] = new ToolCallEnd($index);
    }

    /**
     * Hotový blok, kterému doména nerozumí.
     */
    public function opaque(int $index, OpaqueBlock $block): void
    {
        $this->blocks["{$index}:0"] = ['index' => $index, 'part' => 0, 'block' => $block];
    }

    public function stop(StopReason $reason): void
    {
        $this->stopReason = $reason;
    }

    public function usage(Usage $usage): void
    {
        $this->usage = $usage;
        $this->observedUsage = $usage;
    }

    public function observedUsage(): ?Usage
    {
        return $this->observedUsage;
    }

    /**
     * Události od posledního vyzvednutí.
     *
     * @return list<Event>
     */
    public function drain(): array
    {
        [$events, $this->events] = [$this->events, []];

        return $events;
    }

    /**
     * Důvod zastavení; stream bez něj skončil předčasně.
     *
     * @throws ModelFailed
     */
    public function stopReason(): StopReason
    {
        return $this->stopReason ?? throw ModelFailed::because('stream skončil bez důvodu zastavení.');
    }

    public function reply(): Reply
    {
        $stopReason = $this->stopReason();
        $blocks = $this->blocks;
        usort($blocks, fn (array $a, array $b) => [$a['index'], $a['part']] <=> [$b['index'], $b['part']]);
        $content = [];

        foreach ($blocks as $block) {
            if (isset($block['block'])) {
                $content[] = $block['block'];
            } elseif (isset($block['text'])) {
                // Prázdný textový blok by poskytovatel v dalším kole odmítl.
                $text = implode('', $block['text']);

                if ($text !== '') {
                    $content[] = new Text($text);
                }
            } elseif (isset($block['id'], $block['name'], $block['input'])) {
                $input = implode('', $block['input']);

                // Volání useknuté jiným důvodem než voláním nástroje může mít nedopsaný vstup.
                if ($stopReason !== StopReason::ToolCall && ! JsonObject::isComplete($input)) {
                    continue;
                }

                // Vstup v kanonickém zápisu (bez mezer), aby prošel kodekem tam a zpět beze změny.
                // Vstup, který není JSON objekt, odmítne `JsonObject`; volající dostane ModelFailed.
                $content[] = new ToolCall($block['id'], $block['name'], JsonObject::encode(JsonObject::decode(trim($input) === '' ? '{}' : $input, 'Vstup nástroje')));
            }
        }

        return new Reply($content, $stopReason, $this->usage);
    }
}
