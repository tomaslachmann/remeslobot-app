<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Internal\ProposalCustomer;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;

/**
 * Exekutor zapíše, jak rozhodnutý návrh dopadl, a vloží do jeho subjektu (místnost,
 * rozhovor) událost `proposal.settled`. Vyřízený návrh nechá být.
 */
final readonly class SettleProposal implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(
        public string $proposalId,
        public SettlementOutcome $outcome,
        public ?string $stepId = null,
    ) {}

    /** Zákazník subjektu návrhu: pod stropem neprojde krok nad návrhem jiného zákazníka. */
    public function customerId(): ?string
    {
        return ProposalCustomer::of($this->proposalId);
    }

    public function handle(ActionContext $context): array
    {
        $proposal = LockedAggregate::find(Proposal::class, $this->proposalId);

        if ($proposal->settled_at !== null) {
            return ['proposal_id' => $proposal->id, 'outcome' => $proposal->outcome?->value];
        }

        $proposal->update(['outcome' => $this->outcome, 'settled_at' => now()]);
        AggregateVersion::advance($proposal, $proposal->version);
        $context->record(ProposalSettled::class, $proposal->id, [
            'subject_id' => $proposal->subject_id,
            'outcome' => $this->outcome->value,
            'step_id' => $this->stepId,
        ]);

        return ['proposal_id' => $proposal->id, 'outcome' => $this->outcome->value];
    }
}
