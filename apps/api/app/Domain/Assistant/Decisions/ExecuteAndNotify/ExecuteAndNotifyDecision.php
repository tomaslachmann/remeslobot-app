<?php

namespace App\Domain\Assistant\Decisions\ExecuteAndNotify;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use LogicException;

/**
 * Proveď a oznam: řemeslník parťákovi oblast povolil, nástroj se provede a řemeslník dostane
 * zprávu (oznámení), co parťák udělal: text z výsledku nástroje ({@see ToolOutcome::$notice}),
 * jinak shrnutí odloženého volání. Subjekt zprávy je subjekt odloženého volání, jinak subjekt tahu.
 * Pevné hranice, podpis a idempotence dál hlídá `Actions::run` uvnitř nástroje. Oznámení má klíč odvozený z klíče volání, takže obnovený tah
 * ho nezaloží podruhé; když ho založit nejde, tah spadne a obnoví se (akce se znovu neprovede).
 */
final readonly class ExecuteAndNotifyDecision implements GateDecision
{
    public const string NAME = 'execute_and_notify';

    public function __construct(
        private TurnTools $tools,
        private Proposals $proposals,
        private TurnSubjects $subjects,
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
        $deferral = $tool->defer($call, $run);
        $text = $outcome->notice ?? ($deferral === null
            ? throw new LogicException("Nástroj {$call->name} nemá shrnutí pro zprávu řemeslníkovi.")
            : "Provedeno bez ptaní, oblast je povolená: {$deferral->summary}");
        $key = TurnKey::notice($run->idempotencyKey);
        $subject = $deferral->subject ?? $this->subjects->proposalSubjectOf($run->turn);
        $result = $this->proposals->raise($run->actor(), $run->proposal($call, NoticeType::NAME, $subject, ['text' => $text], $key));
        $proposalId = RaisedProposal::require($result, "Zprávu řemeslníkovi o provedení ({$key})");

        return new ToolOutcome($outcome->text, false, $outcome->actionInvocationId, $proposalId, pendingQuestion: $outcome->pendingQuestion);
    }
}
