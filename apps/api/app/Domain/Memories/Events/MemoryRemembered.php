<?php

namespace App\Domain\Memories\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;

/**
 * Bára si něco zapamatovala; `supersedes_id` je paměť, kterou tím opravila. Co si zapamatovala
 * ani o kom, v payloadu není (ADR 0040), jen druh, druh subjektu (`about`) a původ.
 */
final class MemoryRemembered implements ChangesLinkedRecord, EventType
{
    public function name(): string
    {
        return 'memory.remembered';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'memory';
    }

    public function payload(): array
    {
        return [
            'kind' => Field::oneOf(...MemoryKind::cases()),
            'about' => Field::oneOf(...MemorySubject::cases()),
            'origin' => Field::oneOf(...MemoryOrigin::cases()),
            'supersedes_id' => Field::id()->nullable(),
        ];
    }

    /** Oprava paměti mění i paměť, kterou nahradila: Bára ji přestala držet. */
    public function linkedRecords(): array
    {
        return ['supersedes_id'];
    }
}
