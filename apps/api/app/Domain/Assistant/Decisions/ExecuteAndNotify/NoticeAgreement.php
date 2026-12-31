<?php

namespace App\Domain\Assistant\Decisions\ExecuteAndNotify;

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\TypeAuthorization;

/**
 * Chce řemeslník o úkonu, který brána pustila podle dohody, oznámení (ADR 0051, #2537)? Ptá se rozhodnutí dohod o týchž
 * typech a nad týmiž cíli ({@see CallTargets}), o kterých rozhodla brána (`RiskClassStep`): typ nástroje a typy modulu
 * vybraného voláním. Mluví jen typy, které dohoda povolila; když je jich víc, platí hlasitější. Bez dohody o komunikaci
 * oznámení vznikne jako dosud; tichá hodnota i „jen deník“ ho v této etapě nezaloží (deník úkonu se píše vždy).
 */
final readonly class NoticeAgreement
{
    public function __construct(private TypeAuthorization $agreements) {}

    public function alerts(Actor $actor, TurnTool $tool, ToolCall $call, CallTargets $targets): bool
    {
        $informs = [];
        foreach ([$tool->riskType(), ...($tool instanceof CallRiskTypes ? $tool->callRiskTypes($call) : [])] as $type) {
            $decision = $this->agreements->decide($actor, $type, $targets->targets, $targets->effect);
            if ($decision->reason(Execution::Allow) !== null) {
                $informs[] = $decision->inform;
            }
        }

        return $informs === [] || array_any($informs, fn (Inform $inform): bool => $inform === Inform::Alert);
    }
}
