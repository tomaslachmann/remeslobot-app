<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\PhoneRegionChanged;
use App\Domain\Company\Phone\PhoneRegions;

final readonly class SetPhoneRegion implements Action
{
    public function __construct(public string $region, public int $expectedVersion) {}

    public function handle(ActionContext $context): array
    {
        // Nastavení regionu smí měnit jen vlastník firmy (rozhodnutí #133).
        CompanyRoles::requireOwner($context);
        if (! PhoneRegions::supports($this->region)) {
            throw new Rejection('invalid_phone_region', 'Neplatný telefonní region; použijte podporovaný kód velkými písmeny.');
        }
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        if ($company->phone_region === $this->region) {
            return ['version' => $company->version];
        }
        AggregateVersion::advance($company, $this->expectedVersion);
        $company->update(['phone_region' => $this->region]);
        $context->record(PhoneRegionChanged::class, $company->id, ['version' => $company->version]);

        return ['version' => $company->version];
    }
}
