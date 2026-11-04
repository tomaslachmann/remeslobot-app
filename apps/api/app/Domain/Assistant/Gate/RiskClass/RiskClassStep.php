<?php

namespace App\Domain\Assistant\Gate\RiskClass;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Krok brány podle třídy rizika a samostatnosti (#212): rozhodnutí třídy rizika typu nástroje
 * ({@see TurnTool::riskType()}, statická deklarace, argument modelu ji neobejde) za aktéra, za
 * kterého parťák v režimu jedná, v rozsahu zákazníka tahu. Samostatnost (povolení oblasti pro druh
 * práce a rozsah) dává {@see AreaPermissions}; do #58 je vázané „bez povolení“, parťák se ptá.
 */
final readonly class RiskClassStep implements GateStep
{
    public function __construct(private RiskPolicy $risk) {}

    public function name(): string
    {
        return 'risk_class';
    }

    public function decide(GateCall $call): StepVerdict
    {
        return StepVerdict::of($this->risk->decide($call->mode->actor($call->turn), $call->tool()->riskType(), $call->person()));
    }
}
