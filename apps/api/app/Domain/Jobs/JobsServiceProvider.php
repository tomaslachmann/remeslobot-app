<?php

namespace App\Domain\Jobs;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Jobs\CustomerChange\ActiveAppointmentBlocker;
use App\Domain\Jobs\CustomerChange\ActivePortalLinkBlocker;
use App\Domain\Jobs\CustomerChange\IssuedDocumentBlocker;
use App\Domain\Jobs\CustomerChange\SentQuoteBlocker;
use App\Domain\Jobs\Events\JobBriefKept;
use App\Domain\Jobs\Events\JobContactAdded;
use App\Domain\Jobs\Events\JobContactRemoved;
use App\Domain\Jobs\Events\JobCreated;
use App\Domain\Jobs\Events\JobCustomerChanged;
use App\Domain\Jobs\Events\JobRenamed;
use App\Domain\Jobs\Events\JobSiteSet;
use App\Domain\Jobs\Events\JobStatusChanged;
use App\Domain\Jobs\InboundRouting\JobContact\JobContactRoute;
use App\Domain\Jobs\PersonErasure\JobsErasureStep;
use App\Domain\Jobs\PersonMerge\JobsMergeStep;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul zakázek: typy událostí agregátu zakázky.
 */
final class JobsServiceProvider extends ServiceProvider
{
    /** Tag blokátorů změny zákazníka zakázky ({@see CustomerChange\CustomerChangeBlocker}). */
    public const string CUSTOMER_CHANGE_BLOCKERS = 'jobs.customer_change_blockers';

    /** Tag modulů, které po změně stavu zakázky promítnou svá data ({@see StatusFollowers\JobStatusFollower}). */
    public const string STATUS_FOLLOWERS = 'jobs.status_followers';

    public function register(): void
    {
        $this->app->tag([
            SentQuoteBlocker::class,
            IssuedDocumentBlocker::class,
            ActivePortalLinkBlocker::class,
            ActiveAppointmentBlocker::class,
        ], self::CUSTOMER_CHANGE_BLOCKERS);
        $this->app->tag([JobsMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([JobsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([JobContactRoute::class], RoomsServiceProvider::INBOUND_ROUTES);
        $this->app->tag([
            JobCreated::class,
            JobStatusChanged::class,
            JobContactAdded::class,
            JobContactRemoved::class,
            JobSiteSet::class,
            JobRenamed::class,
            JobCustomerChanged::class,
            JobBriefKept::class,
        ], EventsServiceProvider::TYPES);
    }
}
