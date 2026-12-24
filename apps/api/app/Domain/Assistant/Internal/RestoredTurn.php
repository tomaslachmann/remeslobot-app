<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use Closure;

/**
 * Podklady pro jedno vyhodnocení odpovědi. Další pokus dostane vlastní instanci,
 * protože do té doby mohl přibýt krok nebo zmizet záznam volání.
 */
final class RestoredTurn
{
    private ?TurnSteps $steps = null;

    private ?Prompt $prompt = null;

    private bool $loaded = false;

    /** @var list<array{ToolCall, ToolResult}>|null */
    private ?array $calls = null;

    /** @param  Closure(TurnSteps): ?Prompt  $loadPrompt */
    public function __construct(
        public readonly AssistantTurn $turn,
        private readonly TurnJournal $journal,
        private readonly Closure $loadPrompt,
    ) {}

    public function steps(): TurnSteps
    {
        return $this->steps ??= $this->journal->steps($this->turn);
    }

    public function prompt(): ?Prompt
    {
        // I chybějící nebo nečitelný záznam je výsledek pro celé vyhodnocení.
        if (! $this->loaded) {
            $this->prompt = ($this->loadPrompt)($this->steps());
            $this->loaded = true;
        }

        return $this->prompt;
    }

    /** @return list<array{ToolCall, ToolResult}> */
    public function succeeded(): array
    {
        if ($this->calls !== null) {
            return $this->calls;
        }
        $prompt = $this->prompt();
        $blocks = $prompt === null ? [] : array_merge([], ...array_map(fn ($message) => $message->content, $prompt->messages));
        $results = [];
        foreach ($blocks as $block) {
            if ($block instanceof ToolResult && ! $block->isError) {
                $results[$block->toolCallId] = $block;
            }
        }
        $calls = array_filter($blocks, fn ($block) => $block instanceof ToolCall && isset($results[$block->id]));

        return $this->calls = array_values(array_map(fn (ToolCall $call): array => [$call, $results[$call->id]], $calls));
    }
}
