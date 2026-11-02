<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\ActionContext;
use App\Domain\Proposals\Events\ProposalReminded;
use App\Domain\Proposals\FollowUps\FollowUp;
use App\Domain\Proposals\Proposal;
use DateInterval;
use RuntimeException;

/**
 * Navazující krok registrovaný jen v testu: postrčí po 30 minutách; `$failures` ho nechá selhat.
 */
final class Nudge implements FollowUp
{
    /** Kolikrát má krok ještě selhat výjimkou (rozbitý krok). */
    public static int $failures = 0;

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
        if (self::$failures > 0) {
            self::$failures--;

            throw new RuntimeException('Postrčení selhalo.');
        }
        $proposal->update(['reminded_at' => now()]);
        $context->record(ProposalReminded::class, $proposal->id);
    }
}
