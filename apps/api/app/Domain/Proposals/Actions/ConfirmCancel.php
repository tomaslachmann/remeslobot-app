<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\ProposalStatus;

/**
 * Řemeslník potvrdí nabídnuté zrušení schválení: návrh se stáhne. Jen řemeslník a jen
 * z `cancel_offered`; čekající návrh stahuje parťák ({@see WithdrawProposal}). Jinak
 * `withdraw_not_allowed`, rozhodnutý návrh `already_decided`.
 */
final readonly class ConfirmCancel implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    public function __construct(public string $proposalId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return Decisions::withdraw($context, $this->proposalId, ProposalStatus::CancelOffered, ActorKind::Tradesman);
    }
}
