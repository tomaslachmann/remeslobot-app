<?php

namespace App\Domain\Assistant\Gate\RiskClass;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Internal\CallActor;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Krok brány podle třídy rizika a samostatnosti (#212): rozhodnutí třídy rizika typu nástroje
 * ({@see TurnTool::riskType()}, statická deklarace, argument modelu ji neobejde) za aktéra, za
 * kterého parťák voláním jedná ({@see CallActor}: aktér režimu, nebo člen, na jehož odpověď volání ověřeně navazuje, #1927),
 * nad cíli volání ({@see CallTargets}). Nástroj, u kterého riziko určuje i modul vybraný voláním
 * ({@see CallRiskTypes}, oblast šablony zprávy, #227), přidá typy toho modulu a platí nejpřísnější.
 * Samostatnost (povolení oblasti pro druh práce a rozsah) dává {@see AreaPermissions} z dohod o samostatnosti
 * (#1446); bez dohody se parťák ptá.
 */
final readonly class RiskClassStep implements GateStep
{
    public function __construct(private RiskPolicy $risk, private CallActor $actors) {}

    public function name(): string
    {
        return 'risk_class';
    }

    public function decide(GateCall $call): StepVerdict
    {
        $tool = $call->tool();
        $actor = $this->actors->of($call->mode, $call->turn, $tool, $call->call);
        $targets = $call->targets();
        $verdict = StepVerdict::of($this->risk->decideFor($actor, $tool->riskType(), $targets->targets, $targets->effect));

        foreach ($tool instanceof CallRiskTypes ? $tool->callRiskTypes($call->call) : [] as $type) {
            $verdict = $verdict->and(StepVerdict::of($this->risk->decideFor($actor, $type, $targets->targets, $targets->effect)));
        }

        return $verdict;
    }
}
