<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Parťák navrhl (CONTEXT: Návrh). Obsah návrhu v payloadu není (ADR 0040), čte se z `proposals`.
 */
final class ProposalRaised implements EventType
{
    public function name(): string
    {
        return 'proposal.raised';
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
        return [
            'subject_id' => Field::id(),
            'requires_signature' => Field::boolean(),
            'turn_id' => Field::id()->nullable(),
        ];
    }
}
