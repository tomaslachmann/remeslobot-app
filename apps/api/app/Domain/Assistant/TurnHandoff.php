<?php

namespace App\Domain\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\QuestionType;
use RuntimeException;

/**
 * Otázka řemeslníkovi z tahu (#31): co tah sám nezvládne, předá jako návrh druhu otázka do
 * subjektu tahu, za parťáka, s klíčem `turn:{turn_id}:handoff`. Jeden tah položí nejvýš jednu
 * takovou otázku; opakované volání se stejným textem (obnova, jádro i režim) vrátí tutéž
 * a krok tahu zapíše jednou.
 */
final readonly class TurnHandoff
{
    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
        private TurnJournal $journal,
    ) {}

    /** Vrátí ID otázky. */
    public function ask(AssistantTurn $turn, string $question): string
    {
        $result = $this->proposals->raise(Actor::assistant($turn->companyId), new RaiseProposal(
            type: QuestionType::NAME,
            subjectType: $this->subjects->get($turn->subjectType)->proposalSubject(),
            subjectId: $turn->subjectId,
            payload: ['text' => $question],
            idempotencyKey: TurnKey::handoff($turn->id),
            turnId: $turn->id,
            agentVersion: $turn->agentVersion,
        ));
        $proposalId = $result->data['proposal_id'] ?? null;

        if (! $result->ok() || ! is_string($proposalId)) {
            throw new RuntimeException("Otázku řemeslníkovi z tahu {$turn->id} nešlo položit: {$result->reason}.");
        }
        if (! $this->journal->steps($turn)->hasProposal($proposalId)) {
            $this->journal->recordProposal($turn, $proposalId);
        }

        return $proposalId;
    }
}
