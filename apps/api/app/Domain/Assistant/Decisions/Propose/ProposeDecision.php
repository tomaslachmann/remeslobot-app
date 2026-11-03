<?php

namespace App\Domain\Assistant\Decisions\Propose;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Approval\ApprovalType;

/**
 * Navrhni: nástroj se neprovede, z volání vznikne schválení s odloženým příkazem, které čeká na
 * řemeslníka (návrh §2.4). Návrh nese klíč volání, takže obnovený tah druhý návrh nezaloží;
 * podpis zařízení určí příkaz sám. Model dostane, že nic neprovedl a návrh čeká.
 */
final readonly class ProposeDecision implements GateDecision
{
    public const string NAME = 'propose';

    public const string PENDING = 'Návrh čeká na řemeslníka, bez jeho souhlasu se nic neprovedlo. Řekni to a pokračuj.';

    public function __construct(
        private TurnTools $tools,
        private Proposals $proposals,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        $deferral = $this->tools->get($call->name)->defer($call, $run);

        if ($deferral === null) {
            return ToolOutcome::error("Nástroj {$call->name} jde jen provést, navrhnout řemeslníkovi ho neumíš. Pokračuj bez něj.");
        }
        $result = $this->proposals->raise($run->actor(), new RaiseProposal(
            type: ApprovalType::NAME,
            subjectType: $deferral->subject->type,
            subjectId: $deferral->subject->id,
            payload: ['text' => $deferral->summary, 'command' => ['type' => $deferral->command->name, 'input' => $deferral->command->input]],
            idempotencyKey: $run->idempotencyKey,
            turnId: $run->turn->id,
            toolCallId: $call->id,
            agentVersion: $run->turn->agentVersion,
        ));
        $proposalId = $result->data['proposal_id'] ?? null;

        return $result->ok() && is_string($proposalId)
            ? new ToolOutcome(self::PENDING, actionInvocationId: $result->invocationId, proposalId: $proposalId)
            : ToolOutcome::fromAction($result, "Návrh nešel založit: {$result->reason}");
    }
}
