<?php

namespace App\Domain\Assistant\Gate\ModeAllowlist;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Decisions\Reject\RejectDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Tools\TurnTools;

/**
 * Brána, dokud ji #104 nenahradí tabulkou: provede jen nástroj, který režim tahu má; cokoli
 * jiného odmítne (návrh §2.3, bod 1: nástroj není v režimu → chyba pro model).
 */
final readonly class ModeAllowlistGate implements ToolGate
{
    public function __construct(private TurnTools $tools) {}

    public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict
    {
        $tool = $this->tools->find($call->name);

        return $tool !== null && in_array($turn->mode, $tool->modes(), true)
            ? new GateVerdict(ExecuteDecision::NAME)
            : new GateVerdict(RejectDecision::NAME, "Nástroj {$call->name} tu nemáš. Pokračuj bez něj.");
    }

    public function refuse(ToolCall $call, string $reason): GateVerdict
    {
        return new GateVerdict(RejectDecision::NAME, $reason);
    }
}
