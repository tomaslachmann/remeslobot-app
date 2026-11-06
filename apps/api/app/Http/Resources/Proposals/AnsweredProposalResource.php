<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Proposals\ProposalStatus;
use Illuminate\Http\Request;

/** Výsledek odpovědi na návrh. */
final class AnsweredProposalResource extends ProposalResultResource
{
    /** @return array{proposal_id: string, status: 'answered'} */
    public function toArray(Request $request): array
    {
        return [
            'proposal_id' => $this->proposalId(),
            'status' => ProposalStatus::Answered->value,
        ];
    }
}
