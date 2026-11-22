<?php

namespace App\Domain\CustomerPortal;

use App\Domain\CustomerPortal\Events\PortalLinkIssued;
use App\Domain\CustomerPortal\Events\PortalLinkRevoked;
use App\Domain\CustomerPortal\PersonMerge\PortalLinksMergeStep;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul portálu (CONTEXT: Portál): odkazy do portálu, jejich události a krok sloučení lidí.
 */
final class CustomerPortalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PortalLinksMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([PortalLinkIssued::class, PortalLinkRevoked::class], EventsServiceProvider::TYPES);
    }
}
