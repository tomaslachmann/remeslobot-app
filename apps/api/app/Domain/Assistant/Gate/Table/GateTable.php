<?php

namespace App\Domain\Assistant\Gate\Table;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Script;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\GateSteps;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\TurnTools;

/**
 * Brána nástrojů jako tabulka (návrh §1.4, §2.3): třída rizika × režim × samostatnost × scénář.
 * Každý sloupec je krok brány ({@see GateStep}) v registru; tabulka se ptá kroků v pořadí
 * registrace a platí nejpřísnější rozhodnutí. Odmítnutí další kroky nečekají, takže nástroj mimo
 * režim nic nenačte.
 *
 * Rozhodnutí, které nástroj pustí (proveď, proveď a oznam) nebo z něj udělá návrh, nastaví strop
 * verdiktu s rozsahem zákazníka tahu a výslovným příznakem povolení ({@see VerdictCeiling::gate()},
 * #344): `Actions::run` pak neprovede akci, kterou nástroj spustí, když je přísnější, než brána
 * pustila, nebo se týká jiného zákazníka. Povolení platí, jen když na něm rozhodnutí stojí.
 *
 * TODO(#214): sloupec scénáře (tvrzení `reply_customer` ověřená proti scénáři, {@see Script})
 * přibude jako krok brány; žádný nástroj katalogu v1 podle scénáře nerozhoduje.
 */
final readonly class GateTable implements ToolGate
{
    public function __construct(
        private GateSteps $steps,
        private TurnTools $tools,
        private TurnModes $modes,
    ) {}

    public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict
    {
        $gateCall = new GateCall($call, $turn, $this->modes->of($turn->mode), $this->tools->find($call->name));
        $verdict = StepVerdict::pass();

        foreach ($this->steps->all() as $step) {
            $verdict = $verdict->and($step->decide($gateCall));

            if ($verdict->rejects()) {
                return new GateVerdict($verdict->verdict->value, $verdict->reason);
            }
        }

        return new GateVerdict($verdict->verdict->value, $verdict->reason, VerdictCeiling::gate($verdict->verdict, $gateCall->person(), $verdict->granted));
    }

    public function refuse(ToolCall $call, string $reason): GateVerdict
    {
        return new GateVerdict(Verdict::Reject->value, $reason);
    }
}
