<?php

namespace App\Domain\CustomerPortal\Appointments\Steps;

use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr kroků s termínem ze stránky portálu podle jména (pod {@see CustomerPortalServiceProvider::STEPS}).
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
        return 'Krok s termínem v portálu';
    }

    protected function type(): string
    {
        return PortalStep::class;
    }
}
