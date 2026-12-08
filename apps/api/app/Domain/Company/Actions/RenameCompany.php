<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Company;
use App\Domain\Company\Events\CompanyRenamed;

final readonly class RenameCompany implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, WithoutArea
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
        $context->record(CompanyRenamed::class, $company->id, ['version' => $company->version]);

        return ['version' => $company->version];
    }
}
