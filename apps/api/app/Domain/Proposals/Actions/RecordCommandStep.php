<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Events\ProposalCommandStepExecuted;
use App\Domain\Proposals\Internal\ProposalCustomer;
use App\Domain\Proposals\Proposal;
use App\Domain\Steps\Actions\RecordStep;

/**
 * Exekutor zapíše, že provedl krok příkazu `$step` schváleného příkazu po krocích a že na řadě je další
 * (`proposal.command_step_executed`, #352, D7). Vyřízený návrh nechá být. Krok deníku k provedenému kroku
 * příkazu zapisuje exekutor zvlášť ({@see RecordStep}).
 */
final readonly class RecordCommandStep implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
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
            $context->record(ProposalCommandStepExecuted::class, $proposal->id, ['step' => $this->step]);
        }

        return ['proposal_id' => $proposal->id, 'step' => $this->step];
    }
}
