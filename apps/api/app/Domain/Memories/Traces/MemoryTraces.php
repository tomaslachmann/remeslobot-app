<?php

namespace App\Domain\Memories\Traces;

use App\Domain\Memories\MemoriesServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr stop paměti podle původu (pod {@see MemoriesServiceProvider::TRACES}). Původ bez
 * stopy žádné další místo se slovy paměti nemá.
 *
 * @extends NamedRegistry<MemoryTrace>
 */
final class MemoryTraces extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Stopa paměti';
    }

    protected function type(): string
    {
        return MemoryTrace::class;
    }
}
