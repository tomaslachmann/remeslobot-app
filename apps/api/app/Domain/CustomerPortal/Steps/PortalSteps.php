<?php

namespace App\Domain\CustomerPortal\Steps;

use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr kroků ze stránky portálu podle jména (pod {@see CustomerPortalServiceProvider::STEPS}).
 *
 * @extends NamedRegistry<PortalStep>
 */
final class PortalSteps extends NamedRegistry
{
    public function named(string $name): ?PortalStep
    {
        return $this->find($name);
    }

    protected function kind(): string
    {
        return 'Krok v portálu';
    }

    protected function type(): string
    {
        return PortalStep::class;
    }
}
