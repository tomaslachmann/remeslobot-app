<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Events;

use App\Domain\Events\CueSubject;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Vznikl podnět. V logu jsou jen ID a druhy (ADR 0040); co se stalo, je ve zdroji podnětu. Sám
 * podnět nezakládá: myšlení probudí událost, ne záznam o probuzení.
 */
final class CueRecorded implements EventType
{
    public function name(): string
    {
        return 'assistant.cue_recorded';
    }

    public function version(): int
    {
        return 1;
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
            // TODO(#223), TODO(#224): s druhou hodnotou enum, `Field::oneOf` a test proti CHECK.
            'kind' => Field::code(),
        ];
    }
}
