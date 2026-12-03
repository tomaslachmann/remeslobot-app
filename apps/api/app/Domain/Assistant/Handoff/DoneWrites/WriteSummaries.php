<?php

namespace App\Domain\Assistant\Handoff\DoneWrites;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr vět o provedených zápisech podle jména nástroje (pod {@see AssistantServiceProvider::WRITE_SUMMARIES}).
 * Nový zápis na kartě předání je nový modul a registrace, jádro se nemění.
 *
 * @extends NamedRegistry<WriteSummary>
 */
final class WriteSummaries extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Věta o provedeném zápisu';
    }

    protected function type(): string
    {
        return WriteSummary::class;
    }
}
