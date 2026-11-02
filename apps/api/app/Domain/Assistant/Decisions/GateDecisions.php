<?php

namespace App\Domain\Assistant\Decisions;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr rozhodnutí brány (pod {@see AssistantServiceProvider::DECISIONS}).
 *
 * @extends NamedRegistry<GateDecision>
 */
final class GateDecisions extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Rozhodnutí brány';
    }

    protected function type(): string
    {
        return GateDecision::class;
    }
}
