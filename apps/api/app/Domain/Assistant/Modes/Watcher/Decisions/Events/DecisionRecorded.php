<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions\Events;

use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Myslící tah se rozhodl. V logu jsou jen ID a kódy, žádný text (ADR 0040). */
final class DecisionRecorded implements EventType
{
    public function name(): string
    {
        return 'assistant.decision_recorded';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'assistant_decision';
    }

    public function payload(): array
    {
        return [
            'target_type' => Field::oneOf(...CueSubject::TYPES),
            'target_id' => Field::id(),
            'kind' => Field::oneOf(...DecisionKind::cases()),
            'reason' => Field::oneOf(...DecisionReason::cases()),
        ];
    }
}
