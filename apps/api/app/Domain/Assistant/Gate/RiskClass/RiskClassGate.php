<?php

namespace App\Domain\Assistant\Gate\RiskClass;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Decisions\Reject\RejectDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\InputSchema\InputSchemaCheck;
use App\Domain\Assistant\Gate\ModeAllowlist\ModeAllowlistGate;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;

/**
 * Brána podle třídy rizika (#212): nástroj, který režim má ({@see ModeAllowlistGate}) a jehož vstup
 * odpovídá schématu ({@see InputSchemaCheck}), dostane
 * rozhodnutí třídy rizika svého typu ({@see TurnTool::riskType()}) za aktéra, za kterého parťák
 * v režimu jedná, v rozsahu zákazníka tahu ({@see TurnMode::scope()}). Třída je statická deklarace
 * typu, argument modelu ji neobejde. Rozhodnutí (proveď, proveď a oznam, navrhni, odmítni) je
 * jméno modulu rozhodnutí brány.
 *
 * Rozsah dává režim, ne nástroj (review #348 S2): v rozhovoru se zákazníkem B volání, o kterém
 * nástroj tvrdí zákazníka A ({@see TurnTool::person()}, třeba z termínu podle argumentu modelu),
 * brána odmítne. Rozhodnutí nastaví strop verdiktu s rozsahem a výslovným příznakem povolení
 * ({@see VerdictCeiling::gate()}, #344): `Actions::run` pak neprovede akci, kterou nástroj spustí,
 * když je přísnější, než brána pustila, nebo se týká jiného zákazníka.
 *
 * TODO(#345): tabulka brány třída × režim × samostatnost × scénář; tenhle modul v ní zůstane
 * jako krok třídy rizika a strop nastaví z výsledku tabulky.
 */
final readonly class RiskClassGate implements ToolGate
{
    public const string OTHER_CUSTOMER = 'Tohle se týká jiného zákazníka, než se kterým mluvíš. Pokračuj bez toho.';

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
        $invalid = InputSchemaCheck::violation($tool, $call);
        if ($invalid !== null) {
            return new GateVerdict(RejectDecision::NAME, $invalid);
        }
        $mode = $this->modes->of($turn->mode);
        $scope = $mode->scope($turn);
        $claimed = $tool->person($call, $turn);
        if (! $scope->admits($claimed)) {
            return new GateVerdict(RejectDecision::NAME, self::OTHER_CUSTOMER);
        }
        $person = $scope->person($claimed);
        $decision = $this->risk->decide($mode->actor($turn), $tool->riskType(), $person);

        return new GateVerdict($decision->verdict->value, $decision->reason, VerdictCeiling::gate($decision->verdict, $person, $decision->granted));
    }

    public function refuse(ToolCall $call, string $reason): GateVerdict
    {
        return $this->allowlist->refuse($call, $reason);
    }
}
