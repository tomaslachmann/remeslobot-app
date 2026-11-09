<?php

namespace App\Domain\Routing\Drivers;

use App\Domain\Routing\RoutingEngine;
use App\Support\Registry\NamedRegistry;

/**
 * Registr ovladačů tras podle jména.
 *
 * @extends NamedRegistry<RoutingEngine>
 */
final class RoutingEngines extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Ovladač tras';
    }

    protected function type(): string
    {
        return RoutingEngine::class;
    }
}
