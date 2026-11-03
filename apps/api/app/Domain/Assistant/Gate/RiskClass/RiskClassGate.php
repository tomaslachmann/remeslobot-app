<?php

namespace App\Domain\Assistant\Gate\RiskClass;

use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ModeAllowlist\ModeAllowlistGate;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;

/**
 * Brána podle třídy rizika (#212): nástroj, který režim má ({@see ModeAllowlistGate}), dostane
 * rozhodnutí třídy rizika svého typu ({@see TurnTool::riskType()}) za aktéra, za kterého parťák
 * v režimu jedná, v rozsahu zákazníka, kterého se volání týká ({@see TurnTool::person()}).
 * Třída je statická deklarace typu, argument modelu ji neobejde. Rozhodnutí
 * (proveď, proveď a oznam, navrhni, odmítni) je jméno modulu rozhodnutí brány.
 *
 * TODO(#213): tabulka brány třída × režim × samostatnost × scénář; tenhle modul v ní zůstane
 * jako krok třídy rizika.
 */
final readonly class RiskClassGate implements ToolGate
{
    public function __construct(
        private ModeAllowlistGate $allowlist,
        private TurnTools $tools,
        private TurnModes $modes,
        private RiskPolicy $risk,
    ) {}

    public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict
    {
        $allowed = $this->allowlist->decide($call, $turn);

        if ($allowed->decision !== ExecuteDecision::NAME) {
            return $allowed;
        }
        $tool = $this->tools->get($call->name);
        $decision = $this->risk->decide($this->modes->of($turn->mode)->actor($turn), $tool->riskType(), $tool->person($call, $turn));

        return new GateVerdict($decision->verdict->value, $decision->reason);
    }

    public function refuse(ToolCall $call, string $reason): GateVerdict
    {
        return $this->allowlist->refuse($call, $reason);
    }
}
