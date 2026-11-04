<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\CreatesOwner;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Company;
use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Company\Phone\PhoneRegions;

/**
 * Založí firmu s ID z kontextu příkazu.
 */
final readonly class CreateCompany implements AlwaysConfirm, ConcernsNoCustomer, CreatesOwner
{
    public function __construct(
        public string $slug,
        public string $name,
        public string $phoneRegion = Company::DEFAULT_PHONE_REGION,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        PhoneRegions::assertSupported($this->phoneRegion);
        $company = Company::query()->forceCreate([
            'id' => $context->companyId(),
            'slug' => $this->slug,
            'name' => $this->name,
            'phone_region' => $this->phoneRegion,
        ]);
        $context->record(CompanyCreated::class, $company->id);

        return ['company_id' => $company->id];
    }
}
