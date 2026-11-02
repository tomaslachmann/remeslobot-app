<?php

namespace App\Domain\Proposals\FollowUps\Reminder;

use App\Domain\Actions\ActionContext;
use App\Domain\Proposals\Events\ProposalReminded;
use App\Domain\Proposals\FollowUps\FollowUp;
use App\Domain\Proposals\Proposal;
use DateInterval;

/**
 * Připomenutí po 2 hodinách bez odpovědi, jednou (datový model §9.3); pak už jen ve večerním
 * shrnutí (#76). Oznámení řemeslníkovi pošle konzument události `proposal.reminded` (#33).
 */
final readonly class RemindOnce implements FollowUp
{
    public function name(): string
    {
        return 'remind_once';
    }

    public function delay(): DateInterval
    {
        return new DateInterval('PT2H');
    }

    public function apply(ActionContext $context, Proposal $proposal): void
    {
        $proposal->update(['reminded_at' => now()]);
        $context->record(ProposalReminded::class, $proposal->id);
    }
}
