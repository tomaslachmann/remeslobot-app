<?php

namespace App\Domain\Jobs;

use App\Domain\People\PeopleServiceProvider;
use App\Domain\Jobs\PersonMerge\JobsMergeStep;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Jobs\Events\JobContactAdded;
use App\Domain\Jobs\Events\JobContactRemoved;
use App\Domain\Jobs\Events\JobCreated;
use App\Domain\Jobs\Events\JobSiteSet;
use App\Domain\Jobs\Events\JobStatusChanged;
use Illuminate\Support\ServiceProvider;

/**
 * Modul zakázek: typy událostí agregátu zakázky.
 */
final class JobsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([JobsMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([
            JobCreated::class,
            JobStatusChanged::class,
            JobContactAdded::class,
            JobContactRemoved::class,
            JobSiteSet::class,
        ], EventsServiceProvider::TYPES);
    }
}
