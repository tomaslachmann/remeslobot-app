<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\ProposalStatus;

/**
 * Parťák stáhne čekající návrh, když se realita změnila. Jen parťák a jen z `pending`: návrh
 * s nabídkou zrušení už čeká na řemeslníka ({@see ConfirmCancel}). Jinak `withdraw_not_allowed`,
 * rozhodnutý návrh `already_decided`. S `$anyOpen` i návrh s nabídkou zrušení: vrácení přiřazení
 * ho zruší, ať je jeho rozhodnutí jakkoli staré (#692).
 */
final readonly class WithdrawProposal implements Action, Free
{
    public function __construct(public string $proposalId, public bool $anyOpen = false) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return Decisions::withdraw($context, $this->proposalId, $this->anyOpen ? ProposalStatus::open() : ProposalStatus::Pending, ActorKind::Assistant);
    }
}
