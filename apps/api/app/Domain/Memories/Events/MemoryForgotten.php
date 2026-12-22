<?php

namespace App\Domain\Memories\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/**
 * Řemeslník nechal paměť zapomenout: její text je pryč a zbyla kostra. Co to bylo, už nikde není (ADR 0040).
 * Od verze 2 payload říká, jestli jde o paměť, kterou zapomenout nechal (`requested`), nebo o její starší znění:
 * rozhovoru se hlásí jen ta první, ať je z jednoho úkonu jeden záznam. Verze 1 to nerozlišuje.
 */
final class MemoryForgotten implements TellsConversation
{
    public function name(): string
    {
        return 'memory.forgotten';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'memory';
    }

    public function payload(): array
    {
        return ['requested' => Field::boolean()];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            if ($event->payload['requested'] ?? true) {
                $told[$event->id] = ['action' => 'memory_forgotten', 'memory_id' => $event->aggregateId];
            }
        }

        return $told;
    }
}
