<?php

namespace App\Domain\Assistant\Decisions\ExecuteAndNotify;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use LogicException;
use RuntimeException;

/**
 * Proveď a oznam: řemeslník parťákovi oblast povolil, nástroj se provede a řemeslník dostane
 * zprávu (oznámení), co parťák udělal. Pevné hranice, podpis a idempotence dál hlídá
 * `Actions::run` uvnitř nástroje. Oznámení má klíč odvozený z klíče volání, takže obnovený tah
 * ho nezaloží podruhé; když ho založit nejde, tah spadne a obnoví se (akce se znovu neprovede).
 */
final readonly class ExecuteAndNotifyDecision implements GateDecision
{
    public const string NAME = 'execute_and_notify';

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
        $tool = $this->tools->get($call->name);
        $outcome = $tool->run($call, $run);

        if ($outcome->isError) {
            return $outcome;
        }
        $deferral = $tool->defer($call, $run) ?? throw new LogicException("Nástroj {$call->name} nemá shrnutí pro zprávu řemeslníkovi.");
        $key = TurnKey::notice($run->idempotencyKey);
        $result = $this->proposals->raise($run->actor(), new RaiseProposal(
            type: NoticeType::NAME,
            subjectType: $deferral->subject->type,
            subjectId: $deferral->subject->id,
            payload: ['text' => "Provedeno bez ptaní, oblast je povolená: {$deferral->summary}"],
            idempotencyKey: $key,
            turnId: $run->turn->id,
            toolCallId: $call->id,
            agentVersion: $run->turn->agentVersion,
        ));
        $proposalId = $result->data['proposal_id'] ?? null;

        return $result->ok() && is_string($proposalId)
            ? new ToolOutcome($outcome->text, false, $outcome->actionInvocationId, $proposalId)
            : throw new RuntimeException("Zprávu řemeslníkovi o provedení ({$key}) nešlo založit: {$result->reason}.");
    }
}
