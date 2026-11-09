<?php

namespace App\Domain\Memories\Events;

use App\Domain\Events\EventType;

/**
 * Řemeslník nechal paměť zapomenout: její text je pryč a zbyla kostra. Payload je prázdný, co
 * to bylo, už nikde není (ADR 0040).
 */
final class MemoryForgotten implements EventType
{
    public function name(): string
    {
        return 'memory.forgotten';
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
        return [];
    }
}
