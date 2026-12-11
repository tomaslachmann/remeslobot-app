<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\Internal\ProposalCustomer;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;

/**
 * Provede navazující krok návrhu, na který přišla řada (`proposals:follow-up`). Návrh, který
 * mezitím někdo rozhodl, nebo krok, který už proběhl, nechá být. Krok se pak odplánuje,
 * takže proběhne nejvýš jednou.
 */
final readonly class FollowUpProposal implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $proposalId) {}

    /** Zákazník subjektu návrhu: pod stropem neprojde krok nad návrhem jiného zákazníka. */
    public function customerId(): ?string
    {
        return ProposalCustomer::of($this->proposalId);
    }

    public function handle(ActionContext $context): array
    {
        $proposal = LockedAggregate::find(Proposal::class, $this->proposalId);
        $due = $proposal->status === ProposalStatus::Pending
            && $proposal->follow_up !== null
            && $proposal->follow_up_at !== null
            && $proposal->follow_up_at->lessThanOrEqualTo(now());

        if (! $due) {
            return ['proposal_id' => $proposal->id, 'applied' => null];
        }

        $followUp = app(FollowUps::class)->get($proposal->follow_up);
        $followUp->apply($context, $proposal);
        $proposal->update(['follow_up_at' => null]);
        AggregateVersion::advance($proposal, $proposal->version);

        return ['proposal_id' => $proposal->id, 'applied' => $followUp->name()];
    }
}
