<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Events;

use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Podnět se změnil: vzal ho tah (`turn_id`), nebo ho přesunula stráž (`guard`). V logu jsou jen ID
 * a kódy (ADR 0040). Sám podnět nezakládá.
 */
final class CueUpdated implements EventType
{
    public function name(): string
    {
        return 'assistant.cue_updated';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'assistant_cue';
    }

    public function payload(): array
    {
        return [
            'target_type' => Field::oneOf(...CueSubject::TYPES),
            'target_id' => Field::id(),
            'status' => Field::oneOf(...CueStatus::cases()),
            'turn_id' => Field::id()->nullable(),
            'drop_reason' => Field::oneOf(...CueDropReason::cases())->nullable(),
            'merged_into' => Field::id()->nullable(),
            'guard' => Field::code()->nullable(),
        ];
    }
}
