<?php

namespace App\Domain\Steps\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Steps\StepKind;

/**
 * Do deníku přibyl krok parťáka. Výsledek ani vstup příkazu v payloadu nejsou (ADR 0040).
 */
final class StepRecorded implements EventType
{
    public function name(): string
    {
        return 'assistant_step.recorded';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'assistant_step';
    }

    public function payload(): array
    {
        return [
            'kind' => Field::oneOf(...StepKind::cases()),
            'proposal_id' => Field::id()->nullable(),
            'action_invocation_id' => Field::id()->nullable(),
        ];
    }
}
