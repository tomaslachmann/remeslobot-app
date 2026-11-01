<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Company\Company;

final readonly class RenameCompany implements Action
{
    public function __construct(
        public string $name,
        public int $expectedVersion,
    ) {}

    public function handle(ActionContext $context): array
    {
        $company = Company::query()->findOrFail($context->companyId());

        AggregateVersion::advance($company, $this->expectedVersion);
        $company->update(['name' => $this->name]);

        return ['version' => $company->getAttribute('version')];
    }
}
