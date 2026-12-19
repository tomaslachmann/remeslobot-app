<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;

/**
 * Schválení leží bez odpovědi: nabízí se zrušení. Samo se neprovede ani nezruší.
 */
final class ProposalCancelOffered implements EventType, LeavesRecordUnchanged
{
    public function name(): string
    {
        return 'proposal.cancel_offered';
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
