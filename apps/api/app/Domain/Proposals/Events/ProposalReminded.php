<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;

/**
 * Návrh bez odpovědi se připomněl (jednou; pak už jen ve večerním shrnutí).
 */
final class ProposalReminded implements EventType, LeavesRecordUnchanged
{
    public function name(): string
    {
        return 'proposal.reminded';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'proposal';
    }

    public function payload(): array
    {
        return [];
    }
}
