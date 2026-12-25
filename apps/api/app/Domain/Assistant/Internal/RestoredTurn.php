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

    /**
     * Rozhovor posledního uloženého kroku tahu, jak ho model dostal (#1717): systém i s pamětí nástrojů, kterou tah
     * opravdu měl, i když ji mezitím někdo smazal. `null`, když tah krok nemá nebo záznam nejde obnovit; i to platí
     * pro celé vyhodnocení.
     */
    public function prompt(): ?Prompt
    {
        if (! $this->loaded) {
            $this->prompt = ($this->loadPrompt)($this->steps());
            $this->loaded = true;
        }

        return $this->prompt;
    }

    /**
     * Volání, která tah poslal a která skončila bez chyby, s výsledkem, jak ho model dostal, od nejstaršího (#1717):
     * rozhovor posledního uloženého kroku nese všechna dřívější volání tahu i jejich výsledky; paměť nástrojů
     * z dřívějších tahů je v něm jen textem, ne voláním. Volání z téže odpovědi, jejíž výsledek model ještě neviděl,
     * tu není. Záznam, který nejde obnovit, nedá nic.
     *
     * @return list<array{ToolCall, ToolResult}>
     */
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
