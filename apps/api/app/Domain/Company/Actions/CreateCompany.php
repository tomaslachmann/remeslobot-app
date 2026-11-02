<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\CreatesOwner;
use App\Domain\Company\Company;
use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Company\Phone\PhoneRegions;
use InvalidArgumentException;

/**
 * Založí firmu s ID z kontextu příkazu.
 */
final readonly class CreateCompany implements CreatesOwner
{
    public function __construct(
        public string $slug,
        public string $name,
        public string $phoneRegion = Company::DEFAULT_PHONE_REGION,
    ) {
        if (! PhoneRegions::supports($phoneRegion)) {
            throw new InvalidArgumentException('Neplatný telefonní region; použijte podporovaný kód velkými písmeny.');
        }
    }

    public function handle(ActionContext $context): array
    {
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
