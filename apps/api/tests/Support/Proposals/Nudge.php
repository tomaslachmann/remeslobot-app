<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\ActionContext;
use App\Domain\Proposals\Events\ProposalReminded;
use App\Domain\Proposals\FollowUps\FollowUp;
use App\Domain\Proposals\Proposal;
use DateInterval;

/**
 * Navazující krok registrovaný jen v testu: postrčí po 30 minutách.
 */
final class Nudge implements FollowUp
{
    public function name(): string
    {
        return 'nudge';
    }

    public function delay(): DateInterval
    {
        return new DateInterval('PT30M');
    }

    public function apply(ActionContext $context, Proposal $proposal): void
    {
        $proposal->update(['reminded_at' => now()]);
        $context->record(ProposalReminded::class, $proposal->id);
    }
}
