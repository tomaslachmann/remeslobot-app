<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\CreatesCompany;
use App\Domain\Company\Company;
use App\Domain\Company\Events\CompanyCreated;

/**
 * Založí firmu s ID z kontextu příkazu.
 */
final readonly class CreateCompany implements CreatesCompany
{
    public function __construct(
        public string $slug,
        public string $name,
    ) {}

    public function handle(ActionContext $context): array
    {
        $company = Company::query()->forceCreate([
            'id' => $context->companyId(),
            'slug' => $this->slug,
            'name' => $this->name,
        ]);
        $context->record(CompanyCreated::class, $company->id);

        return ['company_id' => $company->id];
    }
}
