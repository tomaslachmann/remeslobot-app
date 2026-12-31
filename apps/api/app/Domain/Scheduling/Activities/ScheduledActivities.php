<?php

namespace App\Domain\Scheduling\Activities;

use App\Domain\Scheduling\SchedulingServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr pravidelných činností (pod {@see SchedulingServiceProvider::ACTIVITIES}), i těch, které dohodou vypnout nejdou.
 *
 * @extends NamedRegistry<ScheduledActivity>
 */
final class ScheduledActivities extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Pravidelná činnost';
    }

    protected function type(): string
    {
        return ScheduledActivity::class;
    }
}
