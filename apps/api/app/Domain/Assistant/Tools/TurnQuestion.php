<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;

/**
 * Otázka řemeslníkovi z volání nástroje (#345, návrh §1.4): jediné místo, kde nástroj tahu
 * otázku položí (`ask_tradesman`, později `note_from_customer` podle G3). Subjekt dává tah, nikdy
 * argument modelu; návrh nese klíč, tah a volání, takže obnovený tah druhou otázku nepoloží.
 *
 * Co se ptá, určuje obsah z parametru (`kind` a pole modulu obsahu {@see QuestionContent}, který
 * ho ověří): nový druh otázky je nový modul obsahu, ne kopie tohoto kódu.
 */
final readonly class TurnQuestion
{
    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
    ) {}

    /**
     * Položí otázku s obsahem `$content`; model dostane `$asked`, nebo důvod, proč nešla položit.
     *
     * @param  array<string, mixed>  $content
     */
    public function ask(ToolCall $call, ToolRun $run, array $content, string $asked): ToolOutcome
    {
        $turn = $run->turn;
        $subject = $this->subjects->proposalSubjectOf($turn);
        $result = $this->proposals->raise($run->actor(), new RaiseProposal(
            type: QuestionType::NAME,
            subjectType: $subject->type,
            subjectId: $subject->id,
            payload: $content,
            idempotencyKey: $run->idempotencyKey,
            turnId: $turn->id,
            toolCallId: $call->id,
            agentVersion: $turn->agentVersion,
        ));

        return ToolOutcome::ofProposal($result, $asked, 'Otázku nešlo položit');
    }

    /**
     * Položil už tah řemeslníkovi otázku z volání nástroje (jakéhokoli druhu)? Předání tahu
     * (`TurnHandoff`) volání nemá, takže se nepočítá.
     */
    public function askedIn(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn () => Proposal::query()
            ->where('turn_id', $turn->id)->where('type', QuestionType::NAME)->whereNotNull('tool_call_id')->exists());
    }
}
