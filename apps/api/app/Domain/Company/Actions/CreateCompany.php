<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Company\Company;

/**
 * Založí firmu s ID z kontextu příkazu.
 */
final readonly class CreateCompany implements Action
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

        return ['company_id' => $company->id];
    }
}
