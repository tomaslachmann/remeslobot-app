<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Proposals\ProposalStatus;
use Illuminate\Http\Request;

/** Výsledek potvrzení zrušení návrhu. */
final class CancelledProposalResource extends ProposalResultResource
{
    /** @return array{proposal_id: string, status: 'withdrawn'} */
    public function toArray(Request $request): array
    {
        return [
            'proposal_id' => $this->proposalId(),
            'status' => ProposalStatus::Withdrawn->value,
        ];
    }
}
