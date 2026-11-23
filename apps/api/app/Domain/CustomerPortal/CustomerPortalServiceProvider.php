<?php

namespace App\Domain\CustomerPortal;

use App\Domain\CustomerPortal\Appointments\Steps\Cancel\CancelStep;
use App\Domain\CustomerPortal\Appointments\Steps\Confirm\ConfirmStep;
use App\Domain\CustomerPortal\Appointments\Steps\Move\MoveStep;
use App\Domain\CustomerPortal\Appointments\Steps\Pick\PickStep;
use App\Domain\CustomerPortal\Events\PortalLinkIssued;
use App\Domain\CustomerPortal\Events\PortalLinkRevoked;
use App\Domain\CustomerPortal\PersonMerge\PortalLinksMergeStep;
use App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptStep;
use App\Domain\CustomerPortal\Quotes\Steps\Ask\AskStep;
use App\Domain\CustomerPortal\Quotes\Steps\RequestCode\RequestCodeStep;
use App\Domain\CustomerPortal\Steps\PortalSteps;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul portálu (CONTEXT: Portál): odkazy do portálu, jejich události, krok sloučení lidí, kroky
 * ze stránky portálu, mezi nimi vydání kódu před přijetím nabídky.
 */
final class CustomerPortalServiceProvider extends ServiceProvider
{
    /** Kroky ze stránky portálu ({@see PortalSteps}). */
    public const string STEPS = 'customer_portal.steps';

    public function register(): void
    {
        $this->app->tag([ConfirmStep::class, CancelStep::class, MoveStep::class, PickStep::class, AskStep::class, RequestCodeStep::class, AcceptStep::class], self::STEPS);
        PortalSteps::bind($this->app, self::STEPS);
        $this->app->tag([PortalLinksMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([PortalLinkIssued::class, PortalLinkRevoked::class], EventsServiceProvider::TYPES);
    }
}
