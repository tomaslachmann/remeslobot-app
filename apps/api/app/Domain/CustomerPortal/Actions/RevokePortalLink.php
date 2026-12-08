<?php

namespace App\Domain\CustomerPortal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\CustomerPortal\Events\PortalLinkRevoked;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\JobCustomer;

/**
 * Odvolá odkaz do portálu: od té chvíle ukáže stránku s výzvou napsat řemeslníkovi. Odvolání
 * nejde vrátit, příjemce dostane nový odkaz. Už odvolaný odkaz se nemění a událost se nezapíše
 * podruhé. Zákazník odkaz neodvolá (ani cizí, ani přes text zprávy); odkaz jiné firmy je 404.
 */
final readonly class RevokePortalLink implements Action, ConcernsCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public function __construct(public string $linkId) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(PortalLink::class, $this->linkId)->job_id);
    }

    public function handle(ActionContext $context): array
    {
        $link = LockedAggregate::find(PortalLink::class, $this->linkId);
        if ($link->revoked_at === null) {
            $link->revoked_at = now();
            $link->save();
            $context->record(PortalLinkRevoked::class, $link->id, ['job_id' => $link->job_id, 'person_id' => $link->person_id]);
        }

        return ['link_id' => $link->id];
    }
}
