<?php

namespace App\Domain\Assistant\Decisions\Execute;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;

/**
 * Proveď: nástroj se spustí. Pevné hranice, podpis a idempotence dál hlídá `Actions::run`
 * uvnitř nástroje (návrh §2.3, bod 2).
 */
final readonly class ExecuteDecision implements GateDecision
{
    public const string NAME = 'execute';

    public function __construct(private TurnTools $tools) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        return $this->tools->get($call->name)->run($call, $run);
    }

    public function runsTool(): bool
    {
        return true;
    }
}
