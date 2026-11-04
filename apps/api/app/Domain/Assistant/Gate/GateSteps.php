<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr kroků brány (pod {@see AssistantServiceProvider::GATE_STEPS}) v pořadí registrace.
 *
 * @extends NamedRegistry<GateStep>
 */
final class GateSteps extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Krok brány';
    }

    protected function type(): string
    {
        return GateStep::class;
    }
}
