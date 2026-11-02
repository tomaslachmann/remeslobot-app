<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Proposals\SettlementOutcome;

/**
 * Exekutor návrh po rozhodnutí vyřídil: událost v místnosti nebo rozhovoru subjektu, na kterou navazuje další tah parťáka (návrh §2.4).
 */
final class ProposalSettled implements EventType
{
    public function name(): string
    {
        return 'proposal.settled';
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
            'outcome' => Field::oneOf(...SettlementOutcome::cases()),
            'step_id' => Field::id()->nullable(),
        ];
    }
}
