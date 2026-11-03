<?php

namespace App\Domain\Steps\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Výsledek kroku v deníku se změnil (stav odpovědi zákazníkovi). Výsledek v payloadu není
 * (ADR 0040).
 */
final class StepResultChanged implements EventType
{
    public function name(): string
    {
        return 'assistant_step.result_changed';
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
            'proposal_id' => Field::id()->nullable(),
        ];
    }
}
