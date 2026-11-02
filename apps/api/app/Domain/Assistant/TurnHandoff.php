<?php

namespace App\Domain\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Handoff\HandoffType;
use RuntimeException;

/**
 * Předání řemeslníkovi z tahu (#31): co tah sám nezvládl, předá návrhem druhu `handoff` do
 * subjektu tahu, za parťáka, s klíčem `turn:{turn_id}:handoff`. Obsah jsou jen odkazy (rozsah
 * vstupů tahu, čekající nástroje) a kód důvodu, žádný text. Jeden tah předá nejvýš jednou;
 * opakované volání po obnově se stejným obsahem vrátí tentýž návrh a krok tahu zapíše jednou.
 */
final readonly class TurnHandoff
{
    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
        private TurnJournal $journal,
    ) {}

    /** Vrátí ID návrhu předání. */
    public function ask(AssistantTurn $turn, FallbackReason $reason, bool $customerNotified): string
    {
        $steps = $this->journal->steps($turn);
        $result = $this->proposals->raise(Actor::assistant($turn->companyId), new RaiseProposal(
            type: HandoffType::NAME,
            subjectType: $this->subjects->get($turn->subjectType)->proposalSubject(),
            subjectId: $turn->subjectId,
            payload: [
                'reason' => $reason->value,
                'after_input_id' => $turn->afterInputId,
                'last_input_id' => $turn->lastInputId,
                'pending_tools' => $steps->pendingTools(),
                'customer_notified' => $customerNotified,
            ],
            idempotencyKey: TurnKey::handoff($turn->id),
            turnId: $turn->id,
            agentVersion: $turn->agentVersion,
        ));
        $proposalId = $result->data['proposal_id'] ?? null;

        if (! $result->ok() || ! is_string($proposalId)) {
            throw new RuntimeException("Předání řemeslníkovi z tahu {$turn->id} nešlo založit: {$result->reason}.");
        }
        if (! $steps->hasProposal($proposalId)) {
            $this->journal->recordProposal($turn, $proposalId);
        }

        return $proposalId;
    }
}
