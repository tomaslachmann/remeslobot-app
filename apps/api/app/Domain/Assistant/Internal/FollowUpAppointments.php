<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Termíny, na které odkazuje karta, ke které navazující tah patří ({@see TurnFollowUps}); které to jsou,
 * říká karta, ne model. Běžný tah, karta bez termínu nebo nečitelný obsah karty: žádné. Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final readonly class FollowUpAppointments
{
    public function __construct(private TurnFollowUps $followUps, private ProposalTypes $types) {}

    /** @return list<string> */
    public function of(AssistantTurn $turn): array
    {
        $proposalId = $this->followUps->of($turn);
        $proposal = $proposalId === null ? null : Proposal::query()->find($proposalId);
        try {
            return $proposal === null ? [] : ($this->types->find($proposal->type)?->appointmentIds($proposal) ?? []);
        } catch (Rejection) {
            return [];
        }
    }
}
