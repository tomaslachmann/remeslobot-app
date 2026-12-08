<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\TradeAndRegionChanged;
use App\Domain\Company\Profile\TradesmanProfile;

/**
 * Obor a region firmy (#571). Oba údaje celé nahradí: `null` nebo prázdný text údaj smaže.
 * Text je volný, kód mu nerozumí; zná ho model (ADR 0041). Znak NUL odmítne `Actions::run`.
 */
final readonly class SetTradeAndRegion implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, WithoutArea
{
    public function __construct(
        public ?string $trade,
        public ?string $region,
        public int $expectedVersion,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Stejně jako ostatní nastavení firmy.
        CompanyRoles::requireOwner($context);
        $trade = TradesmanProfile::clean($this->trade);
        $region = TradesmanProfile::clean($this->region);
        if (mb_strlen($trade ?? '') > TradesmanProfile::MAX_LENGTH || mb_strlen($region ?? '') > TradesmanProfile::MAX_LENGTH) {
            throw new Rejection('profile_value_too_long', 'Obor i region můžou mít nejvýš '.TradesmanProfile::MAX_LENGTH.' znaků.');
        }
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        if ($company->trade === $trade && $company->region === $region) {
            return ['version' => $company->version];
        }
        AggregateVersion::advance($company, $this->expectedVersion);
        $company->update(['trade' => $trade, 'region' => $region]);
        $context->record(TradeAndRegionChanged::class, $company->id, ['version' => $company->version]);

        return ['version' => $company->version];
    }
}
