<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Řemeslník na návrh odpověděl; první odpověď vyhrála. Odpověď v payloadu není (ADR 0040).
 */
final class ProposalAnswered implements EventType
{
    public function name(): string
    {
        return 'proposal.answered';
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
        return ['answered_by' => Field::id()];
    }
}
