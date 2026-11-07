<?php

namespace App\Domain\Assistant\Decisions\Reject;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use LogicException;

/**
 * Odmítni: nástroj se nespustí a model dostane chybu s důvodem od brány, aby se hranici
 * dozvěděl (návrh §1.3).
 */
final readonly class RejectDecision implements GateDecision
{
    public const string NAME = 'reject';

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        return ToolOutcome::error($verdict->reason ?? throw new LogicException('Odmítnutí brány musí mít důvod pro model.'));
    }

    public function runsTool(): bool
    {
        return false;
    }
}
