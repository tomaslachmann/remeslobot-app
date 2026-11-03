<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;

/** Zamkne firmu z kontextu jako agregát ({@see LockedAggregate}) do konce akce. */
final class LockCompany implements Action, Free
{
    public function handle(ActionContext $context): array
    {
        return ['id' => LockedAggregate::find(Company::class, $context->companyId())->id];
    }
}
