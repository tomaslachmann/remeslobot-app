<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SupersedableType;
use Illuminate\Support\Str;

/** Stažení a založení nástupce jsou jeden příkaz v jedné transakci. */
final readonly class SupersedeProposal implements Action, Free
{
    public function __construct(public string $predecessorId, public RaiseProposal $replacement) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $next = $this->replacement;
        $prior = Str::isUuid($this->predecessorId) ? Proposal::query()->lockForUpdate()->find($this->predecessorId) : null;
        if ($prior === null || $prior->type !== $next->type || $prior->subject_type !== $next->subjectType || $prior->subject_id !== $next->subjectId) {
            throw new Rejection('invalid_predecessor', 'Nahraď jen čekající otázku ze stejného subjektu.');
        }

        $type = app(ProposalTypes::class)->get($prior->type);
        if (! $type instanceof SupersedableType || ! $type->canSupersede($prior->payload) || ! $type->canSupersede($next->payload)) {
            throw new Rejection('supersede_not_allowed', 'Tento obsah otázky nelze nahradit.');
        }

        Decisions::withdraw($context, $prior->id, ProposalStatus::Pending, ActorKind::Assistant);

        return $next->insert($context, $prior);
    }
}
