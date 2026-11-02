<?php

namespace App\Domain\Proposals\FollowUps\CancelOffer;

use App\Domain\Actions\ActionContext;
use App\Domain\Proposals\Events\ProposalCancelOffered;
use App\Domain\Proposals\FollowUps\FollowUp;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use DateInterval;

/**
 * Po 24 hodinách bez odpovědi nabídne zrušení (datový model §9.3). Návrh se sám neprovede
 * ani nezruší: dál jde schválit, nebo řemeslník zrušení potvrdí stažením.
 */
final readonly class OfferCancel implements FollowUp
{
    public function name(): string
    {
        return 'offer_cancel';
    }

    public function delay(): DateInterval
    {
        return new DateInterval('PT24H');
    }

    public function apply(ActionContext $context, Proposal $proposal): void
    {
        $proposal->update(['status' => ProposalStatus::CancelOffered, 'cancel_offered_at' => now()]);
        $context->record(ProposalCancelOffered::class, $proposal->id);
    }
}
