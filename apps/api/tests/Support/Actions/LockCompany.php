<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;

/** Zamkne firmu z kontextu (nebo s ID `$companyId`, třeba neexistující) jako agregát ({@see LockedAggregate}) do konce akce. */
final class LockCompany implements Action, Free
{
    public function __construct(public ?string $companyId = null) {}

    public function handle(ActionContext $context): array
    {
        return ['id' => LockedAggregate::find(Company::class, $this->companyId ?? $context->companyId())->id];
    }
}
