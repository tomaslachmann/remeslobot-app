<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;

/**
 * Návrh je stažený: parťák ho stáhl, nebo řemeslník potvrdil nabídnuté zrušení.
 */
final class ProposalWithdrawn implements EventType
{
    public function name(): string
    {
        return 'proposal.withdrawn';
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
