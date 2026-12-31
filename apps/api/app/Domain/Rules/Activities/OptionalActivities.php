<?php

namespace App\Domain\Rules\Activities;

use App\Domain\Rules\RulesServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr volitelných činností (pod {@see RulesServiceProvider::ACTIVITIES}).
 *
 * @extends NamedRegistry<OptionalActivity>
 */
final class OptionalActivities extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Volitelná činnost';
    }

    protected function type(): string
    {
        return OptionalActivity::class;
    }
}
