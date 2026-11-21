<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Proposals\Events\ProposalStepExecuted;
use App\Domain\Proposals\Internal\ProposalCustomer;
use App\Domain\Proposals\Proposal;

/**
 * Exekutor zapíše, že provedl krok `$step` schváleného příkazu po krocích a že na řadě je další
 * (`proposal.step_executed`, #352, D7). Vyřízený návrh nechá být.
 */
final readonly class RecordExecutedStep implements Action, ConcernsCustomer, ConfirmUntilGranted
{
    public function __construct(
        public string $proposalId,
        public int $step,
    ) {}

    /** Zákazník subjektu návrhu: pod stropem neprojde krok nad návrhem jiného zákazníka. */
    public function customerId(): ?string
    {
        return ProposalCustomer::of($this->proposalId);
    }

    public function handle(ActionContext $context): array
    {
        $proposal = LockedAggregate::find(Proposal::class, $this->proposalId);

        if ($proposal->settled_at === null) {
            $context->record(ProposalStepExecuted::class, $proposal->id, ['step' => $this->step]);
        }

        return ['proposal_id' => $proposal->id, 'step' => $this->step];
    }
}
