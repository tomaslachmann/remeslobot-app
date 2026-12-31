<?php

namespace App\Domain\Scheduling;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Scheduling\Activities\ScheduledActivities;
use App\Domain\Scheduling\Activities\ScheduledActivity;
use App\Domain\Scheduling\Consumers\ReplanActivities;
use Illuminate\Support\ServiceProvider;

/** Plán pravidelných činností (#2533): registr činností, jejich přepočet a příkaz, který pouští splatné. */
final class SchedulingServiceProvider extends ServiceProvider
{
    /** Činnosti ({@see ScheduledActivity}) registruje pod tímto tagem doména, která je dělá. */
    public const string ACTIVITIES = 'scheduling.activities';

    public function register(): void
    {
        ScheduledActivities::bind($this->app, self::ACTIVITIES);
        $this->app->tag([ReplanActivities::class], EventsServiceProvider::CONSUMERS);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RunDueActivitiesCommand::class]);
        }
    }
}
