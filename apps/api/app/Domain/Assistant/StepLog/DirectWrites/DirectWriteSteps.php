<?php

namespace App\Domain\Assistant\StepLog\DirectWrites;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr kroků za přímé zápisy nástrojů podle jména nástroje (pod {@see AssistantServiceProvider::DIRECT_WRITE_STEPS}).
 * Nový přímý zápis je nový modul a registrace, jádro se nemění.
 *
 * @extends NamedRegistry<DirectWriteStep>
 */
final class DirectWriteSteps extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Krok za přímý zápis';
    }

    protected function type(): string
    {
        return DirectWriteStep::class;
    }
}
