<?php

namespace App\Domain\Portal;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Portal\Events\PortalLinkIssued;
use App\Domain\Portal\Events\PortalLinkRevoked;
use App\Domain\Portal\PersonMerge\PortalLinksMergeStep;
use Illuminate\Support\ServiceProvider;

/**
 * Modul portálu (CONTEXT: Portál): odkazy do portálu, jejich události a krok sloučení lidí.
 */
final class PortalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PortalLinksMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([PortalLinkIssued::class, PortalLinkRevoked::class], EventsServiceProvider::TYPES);
    }
}
